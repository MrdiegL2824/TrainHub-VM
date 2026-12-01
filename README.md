# TrainHub para VM Ubuntu

Versão local do TrainHub para executar em uma VM Ubuntu Server com Apache, PHP e PostgreSQL instalado na própria VM. A aplicação não depende do Neon nem da Vercel. O banco remoto existente não é alterado por este repositório.

## Requisitos

- Ubuntu Server 22.04 ou 24.04
- PHP 8.1 ou superior, Apache e extensão `pdo_pgsql`
- PostgreSQL 14 ou superior
- Git

## Preparar a VM

```bash
sudo apt update
sudo apt install -y apache2 git postgresql php libapache2-mod-php php-pgsql php-mbstring php-xml php-curl
sudo systemctl enable --now apache2 postgresql
```

Clone o repositório na pasta pública do Apache:

```bash
cd /var/www/html
sudo git clone https://github.com/MrdiegL2824/TrainHub-VM.git trainhub
sudo chown -R www-data:www-data /var/www/html/trainhub
```

## Criar o banco local

Crie uma senha local para o usuário do banco:

```bash
sudo -u postgres createuser --pwprompt trainhub
sudo -u postgres createdb --owner=trainhub trainhub
```

Inicialize o schema e copie o arquivo de configuração local:

```bash
cd /var/www/html/trainhub
sudo -u postgres psql -d trainhub -v ON_ERROR_STOP=1 -f banco/trainhub-postgres.sql
sudo cp .env.example .env
sudo nano .env
```

No `.env`, informe a senha que acabou de criar e ajuste `APP_URL` para o endereço da VM, por exemplo `http://192.168.1.50/trainhub`. Mantenha `TRAINHUB_DB_SSLMODE=disable` para o PostgreSQL local e `TRAINHUB_RUN_MIGRATIONS=1` na primeira execução. Proteja o arquivo, pois ele contém a senha do banco:

```bash
sudo chown root:www-data .env
sudo chmod 640 .env
```

Crie o primeiro administrador pelo terminal. A senha é solicitada sem ser salva no código:

```bash
sudo -u www-data php banco/criar-admin.php
```

Acesse `http://IP-DA-VM/trainhub/`. Depois que a migração inicial terminar, pode alterar `TRAINHUB_RUN_MIGRATIONS=0` no `.env`.

## Migração dos dados existentes

O arquivo `banco/trainhub-postgres.sql` cria somente a estrutura, sem usuários, senhas de demonstração ou dados pessoais. Para levar os dados existentes do Neon para esta VM, gere um backup PostgreSQL fora do repositório e restaure-o no banco local **depois** de iniciar o PostgreSQL na VM. Não envie arquivos `.dump`, `.backup`, `.env` ou credenciais ao GitHub. Este clone não conecta nem grava no banco remoto.

## Observações

- As telas e regras de negócio continuam no PHP atual; o ambiente da VM usa PostgreSQL local.
- O banco e os arquivos enviados para materiais ficam na máquina/VM. Faça backups locais regulares.
- Os serviços de e-mail para recuperação de senha precisam de SMTP configurado; sem isso, o envio não estará ativo.
- Para atualizar o código: `cd /var/www/html/trainhub && sudo -u www-data git pull`.
