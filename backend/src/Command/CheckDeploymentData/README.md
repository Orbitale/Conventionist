# Liste des suffixes publics

`public_suffix_list.dat` est la *Public Suffix List* (https://publicsuffix.org/), sous licence
Mozilla Public License 2.0 (l'en-tête du fichier la rappelle). Elle sert à la seule commande
`app:check-deployment` (SECURITY SEC-27 / SEC-30) pour calculer le domaine enregistrable du site et
de l'API quand ils sont servis par deux hôtes différents.

Mise à jour : remplacer le fichier par la version courante de
https://publicsuffix.org/list/public_suffix_list.dat (aucun autre changement n'est nécessaire).
