#!/usr/bin/env bash
set -Eeuo pipefail
umask 027

PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ENV_FILE="$PROJECT_DIR/.env"
DB_NAME="trainhub"
DB_USER="trainhub"
SCHEMA_FILE="$PROJECT_DIR/banco/trainhub-postgres.sql"
TEMP_ENV=""
TEMP_APACHE_CONF=""

cleanup() {
    unset DB_PASSWORD
    if [[ -n "$TEMP_ENV" && -f "$TEMP_ENV" ]]; then
        rm -f -- "$TEMP_ENV"
    fi
    if [[ -n "$TEMP_APACHE_CONF" && -f "$TEMP_APACHE_CONF" ]]; then
        rm -f -- "$TEMP_APACHE_CONF"
    fi
}
trap cleanup EXIT

run_privileged() {
    if [[ "${EUID}" -eq 0 ]]; then
        "$@"
    else
        sudo "$@"
    fi
}

run_as_user() {
    local target_user="$1"
    shift
    if [[ "${EUID}" -eq 0 ]]; then
        runuser -u "$target_user" -- "$@"
    else
        sudo -u "$target_user" -- "$@"
    fi
}

if ! command -v apt-get >/dev/null 2>&1; then
    echo "Este instalador requer Ubuntu/Debian com apt." >&2
    exit 1
fi

echo "Instalando Apache, PHP e PostgreSQL local..."
run_privileged apt-get update
run_privileged apt-get install -y apache2 postgresql php libapache2-mod-php php-pgsql php-mbstring php-xml php-curl
run_privileged systemctl enable --now apache2 postgresql

if [[ ! -f "$SCHEMA_FILE" ]]; then
    echo "Schema não encontrado: $SCHEMA_FILE" >&2
    exit 1
fi

if [[ -f "$ENV_FILE" ]]; then
    DB_PASSWORD="$(grep -m1 '^TRAINHUB_DB_PASS=' "$ENV_FILE" | cut -d= -f2- || true)"
    DB_PASSWORD="${DB_PASSWORD%\"}"; DB_PASSWORD="${DB_PASSWORD#\"}"
    DB_PASSWORD="${DB_PASSWORD%\'}"; DB_PASSWORD="${DB_PASSWORD#\'}"
fi

if [[ -z "${DB_PASSWORD:-}" || "$DB_PASSWORD" == "change-this-local-password" ]]; then
    DB_PASSWORD="$(openssl rand -hex 24)"
    if [[ -f "$ENV_FILE" ]]; then
        TEMP_ENV="$(mktemp)"
        awk -v pass="$DB_PASSWORD" '
            /^TRAINHUB_DB_PASS=/ { print "TRAINHUB_DB_PASS=" pass; updated=1; next }
            { print }
            END { if (!updated) print "TRAINHUB_DB_PASS=" pass }
        ' "$ENV_FILE" > "$TEMP_ENV"
        cat "$TEMP_ENV" > "$ENV_FILE"
        rm -f -- "$TEMP_ENV"
        TEMP_ENV=""
    else
    APP_HOST="$(hostname -I 2>/dev/null | awk '{print $1}')"
    APP_HOST="${APP_HOST:-localhost}"
    APP_PATH="$(basename "$PROJECT_DIR")"
    cat > "$ENV_FILE" <<EOF
# Configuração local criada pelo instalador da VM.
TRAINHUB_DB_DRIVER=pgsql
TRAINHUB_DB_HOST=127.0.0.1
TRAINHUB_DB_PORT=5432
TRAINHUB_DB_NAME=$DB_NAME
TRAINHUB_DB_USER=$DB_USER
TRAINHUB_DB_PASS=$DB_PASSWORD
TRAINHUB_DB_SSLMODE=disable
TRAINHUB_RUN_MIGRATIONS=1
APP_URL=http://$APP_HOST/$APP_PATH
TRAINHUB_MAIL_ENABLED=0
TRAINHUB_MAIL_FROM=no-reply@example.com
EOF
    fi
fi

echo "Preparando usuário e banco PostgreSQL..."
run_as_user postgres psql -v ON_ERROR_STOP=1 -c "DO \$\$ BEGIN IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = '$DB_USER') THEN CREATE ROLE $DB_USER LOGIN; END IF; END \$\$;"
run_as_user postgres psql -v ON_ERROR_STOP=1 -v db_password="$DB_PASSWORD" <<'SQL'
ALTER ROLE trainhub WITH LOGIN PASSWORD :'db_password';
SQL

DB_EXISTS="$(run_as_user postgres psql -tAc "SELECT 1 FROM pg_database WHERE datname = '$DB_NAME'")"
if [[ "$DB_EXISTS" != "1" ]]; then
    run_as_user postgres createdb --owner="$DB_USER" "$DB_NAME"
fi

HAS_SCHEMA="$(run_as_user postgres psql -d "$DB_NAME" -tAc "SELECT to_regclass('public.usuarios') IS NOT NULL")"
if [[ "$HAS_SCHEMA" != "t" ]]; then
    echo "Criando as tabelas iniciais..."
    run_as_user postgres psql -d "$DB_NAME" -v ON_ERROR_STOP=1 -f "$SCHEMA_FILE"
else
    echo "Schema existente detectado; os dados atuais serão preservados."
fi

echo "Ajustando permissões do banco para o usuário da aplicação..."
run_as_user postgres psql -d "$DB_NAME" -v ON_ERROR_STOP=1 <<'SQL'
GRANT USAGE, CREATE ON SCHEMA public TO trainhub;
DO $$
DECLARE
    objeto RECORD;
BEGIN
    FOR objeto IN
        SELECT tablename
        FROM pg_tables
        WHERE schemaname = 'public' AND tableowner <> 'trainhub'
    LOOP
        EXECUTE format('ALTER TABLE public.%I OWNER TO trainhub', objeto.tablename);
    END LOOP;

    FOR objeto IN
        SELECT c.relname AS sequencename
        FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = 'public'
          AND c.relkind = 'S'
          AND pg_get_userbyid(c.relowner) <> 'trainhub'
    LOOP
        EXECUTE format('ALTER SEQUENCE public.%I OWNER TO trainhub', objeto.sequencename);
    END LOOP;
END
$$;
SQL

run_privileged chown root:www-data "$ENV_FILE"
run_privileged chmod 640 "$ENV_FILE"
run_privileged install -d -o www-data -g www-data -m 750 "$PROJECT_DIR/uploads"

if [[ "$PROJECT_DIR" == /var/www/html/* ]]; then
    run_privileged chown -R root:www-data "$PROJECT_DIR"
    run_privileged chmod 750 "$PROJECT_DIR"
    run_privileged find "$PROJECT_DIR" -type d -exec chmod 750 {} +
    run_privileged find "$PROJECT_DIR" -type f -exec chmod 640 {} +
    run_privileged chmod 640 "$ENV_FILE"
fi

TEMP_APACHE_CONF="$(mktemp)"
cat > "$TEMP_APACHE_CONF" <<EOF
<Directory "$PROJECT_DIR">
    Options -Indexes
    <FilesMatch "^(\.|.*\.(sql|dump|backup|log))$">
        Require all denied
    </FilesMatch>
</Directory>
<Directory "$PROJECT_DIR/.git">
    Require all denied
</Directory>
EOF
run_privileged install -m 644 "$TEMP_APACHE_CONF" /etc/apache2/conf-available/trainhub-vm.conf
run_privileged a2enconf trainhub-vm >/dev/null
run_privileged apache2ctl configtest
run_privileged systemctl reload apache2
rm -f -- "$TEMP_APACHE_CONF"
TEMP_APACHE_CONF=""

ADMIN_EXISTS="$(run_as_user postgres psql -d "$DB_NAME" -tAc "SELECT EXISTS (SELECT 1 FROM usuarios WHERE perfil = 'admin')")"
if [[ "$ADMIN_EXISTS" != "t" ]]; then
    echo "Crie a conta inicial de administrador:"
    run_as_user www-data php "$PROJECT_DIR/banco/criar-admin.php"
else
    echo "Administrador existente detectado; nenhuma conta foi alterada."
fi

echo
echo "Instalação local concluída. Abra a URL configurada em $ENV_FILE."
echo "Ajuste APP_URL nesse arquivo se o endereço da VM mudar."
