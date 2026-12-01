#!/usr/bin/env bash
# Sauvegarde de la base (MariaDB/MySQL) et des photos dans ~/backups/dab, avec rotation.
#   bash bin/backup.sh            -> sauvegarde
#   KEEP_DAYS=30 bash bin/backup.sh
# À planifier avec cron (voir README « Sauvegardes »). Les mots de passe ne passent jamais en ligne de commande.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DEST="${BACKUP_DIR:-$HOME/backups/dab}"
KEEP_DAYS="${KEEP_DAYS:-14}"
STAMP="$(date +%Y%m%d-%H%M%S)"

mkdir -p "$DEST"
chmod 700 "$DEST"
umask 077

# 1) DATABASE_URL : variable d'environnement, sinon la configuration de l'application
#    (.env.local.php s'il existe, sinon .env + .env.local, comme Symfony), sinon lecture directe de .env.local
URL="${DATABASE_URL:-}"
if [ -z "$URL" ]; then
  URL="$(cd "$ROOT" && php -r '
    $r = getcwd();
    if (is_file("$r/.env.local.php")) { $e = require "$r/.env.local.php"; if (!empty($e["DATABASE_URL"])) { echo $e["DATABASE_URL"]; exit; } }
    if (is_file("$r/vendor/autoload.php")) {
      require "$r/vendor/autoload.php";
      (new Symfony\Component\Dotenv\Dotenv())->usePutenv(false)->bootEnv("$r/.env");
      echo $_SERVER["DATABASE_URL"] ?? $_ENV["DATABASE_URL"] ?? "";
    }
  ' 2>/dev/null || true)"
fi
for F in "$ROOT/.env.local" "$ROOT/.env"; do
  if [ -z "$URL" ] && [ -f "$F" ]; then
    URL="$(grep -E '^DATABASE_URL=' "$F" | tail -n1 | cut -d= -f2- | sed -e "s/^['\"]//" -e "s/['\"]$//")"
  fi
done
[ -n "$URL" ] || { echo "DATABASE_URL introuvable (vérifiez .env.local ou .env.local.php ; ou lancez : DATABASE_URL='mysql://…' bash bin/backup.sh)" >&2; exit 1; }

# 2) Fichier d'options temporaire pour mysqldump (identifiants décodés par PHP)
CNF="$(mktemp)"
trap 'rm -f "$CNF"' EXIT
DB_NAME="$(DBURL="$URL" php -r '
  $u = parse_url(getenv("DBURL"));
  if (!$u || !in_array($u["scheme"] ?? "", ["mysql", "mariadb"], true)) { fwrite(STDERR, "Seules les bases mysql/mariadb sont gérées par ce script\n"); exit(1); }
  $q = "[client]\nuser=\"".addcslashes(urldecode($u["user"] ?? ""), "\"\\")."\"\npassword=\"".addcslashes(urldecode($u["pass"] ?? ""), "\"\\")."\"\nhost=\"".($u["host"] ?? "127.0.0.1")."\"\nport=".($u["port"] ?? 3306)."\n";
  file_put_contents($argv[1], $q);
  echo ltrim($u["path"] ?? "", "/");
' "$CNF")"
[ -n "$DB_NAME" ] || { echo "Nom de base introuvable" >&2; exit 1; }

# 3) Base
SQL="$DEST/db-$STAMP.sql.gz"
mysqldump --defaults-extra-file="$CNF" --single-transaction --routines --default-character-set=utf8mb4 "$DB_NAME" | gzip -9 > "$SQL"
[ -s "$SQL" ] || { echo "Dump vide" >&2; rm -f "$SQL"; exit 1; }

# 4) Photos (suit le lien symbolique public/uploads)
UP="$(readlink -f "$ROOT/public/uploads")"
if [ -d "$UP" ]; then
  tar -czf "$DEST/uploads-$STAMP.tar.gz" -C "$UP" .
fi

# 5) Rotation
find "$DEST" -maxdepth 1 -type f \( -name 'db-*.sql.gz' -o -name 'uploads-*.tar.gz' \) -mtime +"$KEEP_DAYS" -delete

echo "Sauvegarde terminée : $(basename "$SQL") + uploads ($(du -sh "$DEST" | cut -f1) au total dans $DEST)"
