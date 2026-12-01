# TrainHub para VM Ubuntu

Versão local do TrainHub para executar em uma VM Ubuntu Server com Apache, PHP e PostgreSQL instalado na própria VM. A aplicação não depende do Neon nem da Vercel. O banco remoto existente não é alterado por este repositório.

## Requisitos

- Ubuntu Server 22.04 ou 24.04
- PHP 8.1 ou superior, Apache e extensão `pdo_pgsql`
- PostgreSQL 14 ou superior
- Git

## Instalação automática

```bash
sudo apt install -y git
```

Clone o repositório na pasta pública do Apache:

```bash
cd /var/www/html
sudo git clone https://github.com/MrdiegL2824/TrainHub-VM.git trainhub
sudo bash /var/www/html/trainhub/scripts/instalar-vm.sh
```

O instalador instala os pacotes necessários, inicia os serviços, gera uma senha local aleatória para o banco, cria o usuário e o banco PostgreSQL, importa o schema se ele ainda não existir, grava a configuração privada em `.env` e solicita os dados do primeiro administrador. Não apaga tabelas nem dados em uma instalação já existente. O arquivo `.env` fica ignorado pelo Git e com acesso restrito.

Ao terminar, abra a URL indicada pelo instalador. Se o IP da VM mudar, atualize `APP_URL` em `/var/www/html/trainhub/.env`.

## Migração dos dados existentes

O arquivo `banco/trainhub-postgres.sql` cria somente a estrutura, sem usuários, senhas de demonstração ou dados pessoais. Para levar os dados existentes do Neon para esta VM, gere um backup PostgreSQL fora do repositório e restaure-o no banco local **depois** de iniciar o PostgreSQL na VM. Não envie arquivos `.dump`, `.backup`, `.env` ou credenciais ao GitHub. Este clone não conecta nem grava no banco remoto.

## Observações

- As telas e regras de negócio continuam no PHP atual; o ambiente da VM usa PostgreSQL local.
- O banco e os arquivos enviados para materiais ficam na máquina/VM. Faça backups locais regulares.
- Os serviços de e-mail para recuperação de senha precisam de SMTP configurado; sem isso, o envio não estará ativo.
- Para atualizar o código: `sudo git -C /var/www/html/trainhub pull`.
