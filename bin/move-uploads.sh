#!/usr/bin/env bash
# Déplace public/uploads/ HORS du projet et laisse un lien symbolique à la place.
# À lancer UNE fois, depuis la racine de l'API :  bash bin/move-uploads.sh
# Ensuite, redéployer l'API (même en supprimant/écrasant le dossier du projet) ne touche plus aux photos
# tant que le dossier cible (par défaut ~/dab-uploads) n'est pas supprimé.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TARGET="${1:-$HOME/dab-uploads}"
LINK="$ROOT/public/uploads"

if [ -L "$LINK" ]; then
  echo "Déjà fait : public/uploads pointe vers $(readlink -f "$LINK")"
  exit 0
fi

mkdir -p "$TARGET"
if [ -d "$LINK" ]; then
  # Copie sans écraser ce qui existe déjà dans la cible
  cp -a -n "$LINK"/. "$TARGET"/ 2>/dev/null || true
  OLD="$HOME/dab-uploads.old-$(date +%Y%m%d%H%M%S)"   # hors de public/ : rien n'est servi au public
  mv "$LINK" "$OLD"
fi
ln -s "$TARGET" "$LINK"
chmod -R u+rwX "$TARGET"

echo "OK : public/uploads -> $TARGET"
echo "Fichiers dans la cible : $(find "$TARGET" -type f | wc -l)"
echo "Vérifiez une photo dans le navigateur, puis vous pourrez supprimer l'ancien dossier : ${OLD:-aucun}"
