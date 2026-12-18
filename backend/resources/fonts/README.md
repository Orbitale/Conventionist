# Polices des badges PDF

IBM Plex Sans (SIL Open Font License 1.1, voir `LICENSE-IBM-Plex.txt`), embarquée en sous-ensemble
dans les PDF de badges (ARCHITECTURE §3.5).

- `source/*.ttf` : fichiers d'origine (dépôt `IBM/plex`, `packages/plex-sans/fonts/complete/ttf`).
- `*.json`, `*.z`, `*.ctg.z` : définitions converties pour `tecnickcom/tc-lib-pdf`. Les trois
  fichiers d'une police doivent rester côte à côte.

Régénérer après un changement de police ou une montée de version majeure de `tc-lib-pdf-font` :

```bash
cd backend
php vendor/tecnickcom/tc-lib-pdf-font/util/convert.php --outpath=resources/fonts \
    --type=TrueTypeUnicode --flags=32 --encoding_id=10 \
    --fonts=resources/fonts/source/IBMPlexSans-Regular.ttf,resources/fonts/source/IBMPlexSans-SemiBold.ttf
```
