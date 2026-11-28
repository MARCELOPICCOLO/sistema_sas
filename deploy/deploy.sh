#!/usr/bin/env bash
#
# Atualiza o Prumo na VPS (sem Docker): código, dependências, banco e front.
#
# Uso, a partir da pasta do projeto (ex.: /var/www/prumo):
#   bash deploy/deploy.sh                 # atualiza tudo (git pull + back + front)
#   bash deploy/deploy.sh --sem-git       # usa o código que já está na pasta
#   bash deploy/deploy.sh --sem-front     # não gera o build do front (ex.: dist enviado do PC)
#
# Variáveis opcionais:
#   API_URL=https://seudominio.com.br/api   URL da API usada no build do front
#                                           (padrão: lida de frontend/.env.production)
#   PHP_FPM_SERVICE=php8.3-fpm              serviço do PHP-FPM a recarregar
#                                           (padrão: detectado pela versão do "php")
#
# Na primeira instalação, siga antes o deploy/README.md (banco, .env, seed, Nginx).

set -euo pipefail

RAIZ="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
USAR_GIT=1
USAR_FRONT=1

for arg in "$@"; do
  case "$arg" in
    --sem-git)   USAR_GIT=0 ;;
    --sem-front) USAR_FRONT=0 ;;
    -h|--help)   sed -n '2,17p' "$0"; exit 0 ;;
    *) echo "Opção desconhecida: $arg (use --help)"; exit 1 ;;
  esac
done

passo() { printf '\n\033[1;34m==> %s\033[0m\n' "$1"; }
erro()  { printf '\n\033[1;31mERRO: %s\033[0m\n' "$1" >&2; exit 1; }

# ---------------------------------------------------------------- checagens
command -v php >/dev/null      || erro "PHP não encontrado. Veja deploy/README.md (passo 1)."
command -v composer >/dev/null || erro "Composer não encontrado. Veja deploy/README.md (passo 1)."
[ -f "$RAIZ/backend/.env" ]    || erro "backend/.env não existe. Faça a primeira instalação (deploy/README.md, passo 3)."

if grep -qE '^APP_DEBUG=true' "$RAIZ/backend/.env"; then
  erro "backend/.env está com APP_DEBUG=true. Em produção use APP_DEBUG=false."
fi

PHP_VERSAO="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
PHP_FPM_SERVICE="${PHP_FPM_SERVICE:-php${PHP_VERSAO}-fpm}"

# ---------------------------------------------------------------- código
if [ "$USAR_GIT" -eq 1 ]; then
  passo "Baixando a versão mais recente (git pull)"
  git -C "$RAIZ" pull --ff-only
fi

# ---------------------------------------------------------------- backend
cd "$RAIZ/backend"

# storage/ e bootstrap/cache/ são gravados pelo PHP-FPM (www-data) e pelos comandos
# deste script (seu usuário): os dois compartilham o grupo www-data.
ajustar_permissoes() {
  sudo chown -R "$(id -un)":www-data storage bootstrap/cache
  sudo chmod -R ug+rwX storage bootstrap/cache
  sudo find storage bootstrap/cache -type d -exec chmod g+s {} +
}

passo "Ajustando permissões de storage/ e bootstrap/cache/"
ajustar_permissoes

passo "Instalando dependências do backend"
composer install --no-dev --optimize-autoloader --no-interaction

passo "Colocando a API em manutenção durante a atualização"
php artisan down --retry=15 || true
# Se algo falhar daqui em diante, a API volta ao ar mesmo assim.
trap 'php artisan up >/dev/null 2>&1 || true' EXIT

passo "Atualizando o banco (migrations)"
php artisan migrate --force

passo "Gerando caches de configuração e rotas"
php artisan config:cache
php artisan route:cache

ajustar_permissoes

php artisan up
trap - EXIT

# ---------------------------------------------------------------- frontend
if [ "$USAR_FRONT" -eq 1 ]; then
  cd "$RAIZ/frontend"

  if ! command -v npm >/dev/null; then
    echo "npm não encontrado: pulando o build do front."
    echo "Gere no seu PC (npm run build) e envie frontend/dist, ou instale o Node.js 22."
  else
    if [ -n "${API_URL:-}" ]; then
      echo "VITE_API_URL=${API_URL}" > .env.production
    fi
    [ -f .env.production ] || erro "Defina a URL da API: API_URL=https://seudominio.com.br/api bash deploy/deploy.sh"

    passo "Gerando o build do front ($(grep VITE_API_URL .env.production))"
    npm ci --no-audit --no-fund
    npm run build
  fi
fi

# ---------------------------------------------------------------- serviços
passo "Recarregando PHP-FPM ($PHP_FPM_SERVICE)"
sudo systemctl reload "$PHP_FPM_SERVICE"

# Recarrega o servidor web em uso (Caddy ou Nginx), validando a configuração antes.
if systemctl is-active --quiet caddy; then
  passo "Recarregando Caddy"
  sudo caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile
  sudo systemctl reload caddy
elif systemctl is-active --quiet nginx; then
  passo "Recarregando Nginx"
  sudo nginx -t
  sudo systemctl reload nginx
else
  echo "Nenhum servidor web ativo (caddy ou nginx) encontrado: nada a recarregar."
fi

passo "Deploy concluído"
