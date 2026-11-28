# Deploy do Prumo numa VPS (sem Docker)

Front e API ficam no mesmo domínio, atrás de um único servidor web (Caddy ou Nginx):

```
https://seudominio.com.br/        → front (frontend/dist)
https://seudominio.com.br/api/…   → Laravel (PHP-FPM)
```

Arquivos desta pasta:

| Arquivo | Para quê |
|---|---|
| `Caddyfile-prumo` | Site no **Caddy** (front + API, HTTPS automático). Use se a VPS já tem Caddy. |
| `nginx-prumo.conf` | Site no **Nginx** (front + API). Use se a VPS não tem outro servidor web. |
| `deploy.sh` | Atualiza tudo depois da primeira instalação; recarrega o Caddy ou o Nginx, o que estiver ativo. |

> **Use só um servidor web.** Se a VPS já tem Caddy (ou outro) nas portas 80/443, não instale o Nginx: acrescente o bloco do `Caddyfile-prumo` ao `/etc/caddy/Caddyfile` e pule o passo 5 deste guia. Nesse caso, o `certbot` também não é necessário.

Os comandos abaixo são para **Ubuntu 24.04 LTS** (o PHP 8.3 vem dos repositórios padrão) e consideram que o **MySQL já está instalado** na VPS. Troque `seudominio.com.br` pelo seu domínio.

---

## Primeira instalação

### 1. Pacotes

```bash
sudo apt update
sudo apt install -y nginx git unzip \
  php8.3-fpm php8.3-mysql php8.3-mbstring php8.3-xml php8.3-bcmath \
  php8.3-gd php8.3-zip php8.3-curl php8.3-intl
curl -sS https://getcomposer.org/installer | php && sudo mv composer.phar /usr/local/bin/composer
```

Node.js 22, para gerar o build do front na própria VPS (o Ubuntu 24.04 traz só o Node 18):

```bash
curl -fsSL https://deb.nodesource.com/setup_22.x | sudo -E bash -
sudo apt install -y nodejs
node -v    # deve mostrar v22.x
```

Se preferir não instalar o Node na VPS, gere o build no seu PC e envie a pasta `frontend/dist` (veja o passo 4).

O `php8.3-mysql` é só o driver que o PHP usa para conversar com o MySQL que você já tem; ele não instala outro MySQL.

### 2. Banco (no MySQL já instalado)

Confira a versão e se o serviço está rodando. O projeto funciona com MySQL 8.0 ou mais novo (ou MariaDB 10.6+):

```bash
mysql --version
sudo systemctl status mysql --no-pager    # no MariaDB: mariadb
```

Crie um banco e um usuário só para o Prumo. Se o MySQL já é usado por outros sistemas, não reaproveite o usuário `root` nem o banco deles:

```bash
sudo mysql          # ou: mysql -u root -p   (se o root tiver senha)
```
```sql
CREATE DATABASE prumo CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'prumo'@'localhost' IDENTIFIED BY 'troque-por-uma-senha-forte';
GRANT ALL PRIVILEGES ON prumo.* TO 'prumo'@'localhost';
EXIT;
```

Teste o acesso com o usuário novo:

```bash
mysql -u prumo -p prumo -e "SELECT 1;"
```

Se o MySQL estiver em outro servidor ou num container Docker (e não direto na VPS), use o endereço dele em `DB_HOST` no passo 3 e, no `CREATE USER`, troque `'localhost'` pelo IP de onde o Prumo vai conectar.

### 3. Código e backend

```bash
sudo mkdir -p /var/www/prumo && sudo chown "$USER" /var/www/prumo
git clone <url-do-repositorio> /var/www/prumo
cd /var/www/prumo/backend
composer install --no-dev --optimize-autoloader
cp .env.example .env
```

Edite `backend/.env`:

```ini
APP_ENV=production
APP_DEBUG=false
APP_URL=https://seudominio.com.br

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=prumo
DB_USERNAME=prumo
DB_PASSWORD=troque-por-uma-senha-forte

CORS_ALLOWED_ORIGINS=https://seudominio.com.br

# Usuário inicial criado pelo seed (defina antes de rodar o seed)
SEED_ADMIN_USERNAME=admin
SEED_ADMIN_PASSWORD=troque-esta-senha
```

Depois:

```bash
php artisan key:generate --force
php artisan jwt:secret --force
php artisan migrate --force
php artisan db:seed --force     # só nesta primeira vez
```

> O `backend/.env` guarda senhas e chaves: nunca envie para o repositório.

### 4. Front

Informe a URL da API usada no build:

```bash
echo 'VITE_API_URL=https://seudominio.com.br/api' > /var/www/prumo/frontend/.env.production
```

O build é feito pelo `deploy.sh` no passo 6. Se preferir gerar no seu PC, crie o mesmo `.env.production` em `frontend/`, rode `npm ci && npm run build` e envie a pasta `frontend/dist` para `/var/www/prumo/frontend/dist`.

### 5. Nginx e HTTPS

```bash
cd /var/www/prumo
sed -i 's/seudominio.com.br/SEU-DOMINIO-AQUI/' deploy/nginx-prumo.conf
ls /run/php/          # no Ubuntu 24.04 deve aparecer php8.3-fpm.sock (já é o do arquivo)
sudo cp deploy/nginx-prumo.conf /etc/nginx/sites-available/prumo
sudo ln -s /etc/nginx/sites-available/prumo /etc/nginx/sites-enabled/
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t && sudo systemctl reload nginx

sudo apt install -y certbot python3-certbot-nginx
sudo certbot --nginx -d SEU-DOMINIO-AQUI
```

O domínio precisa já apontar (DNS) para o IP da VPS antes do `certbot`.

### 6. Primeiro deploy

```bash
cd /var/www/prumo
bash deploy/deploy.sh --sem-git          # acrescente --sem-front se enviou o dist do PC
```

Acesse `https://seudominio.com.br`, entre com o usuário do seed e **troque a senha**.

---

## Atualizações

```bash
cd /var/www/prumo
bash deploy/deploy.sh
```

O script faz `git pull`, instala as dependências, põe a API em manutenção, roda as migrations, gera os caches, refaz o build do front e recarrega PHP-FPM e Nginx. Ele para com erro se o `.env` estiver com `APP_DEBUG=true`.

Opções: `--sem-git` (usa o código já na pasta), `--sem-front` (não refaz o build) e `--help`.

---

## Segurança básica

```bash
sudo ufw allow OpenSSH
sudo ufw allow 'Nginx Full'
sudo ufw enable
```

- O MySQL deve escutar só em `127.0.0.1` (padrão do Ubuntu). Não abra a porta 3306.
- Faça backup do banco com frequência, por exemplo com um cron diário de `mysqldump prumo > backup-$(date +%F).sql`.

## Problemas comuns

| Sintoma | Causa provável |
|---|---|
| Tela de login abre, mas o login não responde | `VITE_API_URL` errado no build do front ou socket do PHP errado no Nginx. |
| Erro 500 na API | Veja `backend/storage/logs/laravel.log`; costuma ser `.env` (banco) ou permissão em `storage/`. |
| 404 ao recarregar uma página do sistema | Falta o `try_files ... /index.html` do Nginx (está no `nginx-prumo.conf`). |
| Alteração no `.env` não fez efeito | Rode `php artisan config:cache` (ou o `deploy.sh`). |
