/**
 * Longueurs maximales des champs (FS RT-08 ; docs/SECURITY.md, annexe A). Une seule source pour
 * l'interface, identique aux contraintes `Assert\Length` de l'API : un champ n'accepte jamais plus
 * que l'API, et ne refuse jamais ce qu'elle accepte. À lire ici plutôt que d'écrire un nombre :
 *
 *     <TextField {form} name="name" label={…} maxlength={LIMITS.name} required />
 */
export const LIMITS = {
	/** Noms : personne, évènement, lieu, plan, poste, équipe, activité ; ville ; ligne de badge. */
	name: 120,
	/** Adresse e-mail. */
	email: 254,
	/** Numéro de téléphone. */
	phone: 30,
	/** Ligne longue : adresse postale, public visé, adresse web. */
	line: 500,
	/** Messages, consignes, motifs, commentaires, notes. */
	text: 2000,
	/** Texte mis en forme : descriptions, textes légaux. */
	richText: 10_000,
	/** Libellé de rôle imprimé sur un badge. */
	badgeLabel: 40,
	/** Mot de passe. */
	password: 128
} as const;
