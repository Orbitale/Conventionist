/**
 * Contexte de la page courante, lu par les mises en page : fil d'Ariane et mode pleine largeur.
 * Les pages ne l'écrivent pas directement : elles passent `breadcrumb` et `fullWidth` à `Page`.
 */
export type Crumb = {
	/** Libellé déjà traduit (ou nom d'un objet). */
	label: string;
	/** Chemin sous `/{locale}` (`/manage/venues`) ; absent pour la page courante. */
	to?: string;
};

const state = $state<{ breadcrumb: Crumb[]; fullWidth: boolean; title: string }>({
	breadcrumb: [],
	fullWidth: false,
	title: ''
});

export const pageContext = {
	get breadcrumb(): Crumb[] {
		return state.breadcrumb;
	},
	/** Frise, éditeur de plan : le contenu occupe toute la largeur. */
	get fullWidth(): boolean {
		return state.fullWidth;
	},
	get title(): string {
		return state.title;
	}
};

export function setPageContext(next: {
	breadcrumb?: Crumb[];
	fullWidth?: boolean;
	title?: string;
}) {
	state.breadcrumb = next.breadcrumb ?? [];
	state.fullWidth = next.fullWidth ?? false;
	state.title = next.title ?? '';
}

export function resetPageContext(): void {
	setPageContext({});
}
