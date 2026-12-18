/**
 * Caractères qui ne se voient pas mais changent ce qu'on lit : contrôle, sens d'écriture, largeur
 * nulle, remplissage. Même liste que `is_invisible` dans `src-tauri/src/instance_info.rs`.
 */
const INVISIBLE =
	/\p{Cc}|\p{Cf}|\u034f|\u115f|\u1160|\u17b4|\u17b5|[\u180b-\u180f]|\u3164|\uffa0/gu;

export function withoutInvisible(text: string): string {
	return text.replace(INVISIBLE, '');
}
