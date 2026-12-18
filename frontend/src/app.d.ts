// Voir https://svelte.dev/docs/kit/types#app.d.ts
declare global {
	/** Vrai en développement et dans les constructions de test (`vite.config.ts`). */
	const __KIT_PAGE__: boolean;

	namespace App {
		// interface Error {}
		// interface Locals {}
		// interface PageData {}
		// interface PageState {}
		// interface Platform {}
	}
}

export {};
