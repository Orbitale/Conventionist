// Refuse l'affichage dans le cadre d'un autre site (SEC-27) : `frame-ancestors` ne peut pas être porté
// par la CSP en <meta>, et un site statique hébergé à part n'a pas toujours d'en-têtes.
// Fichier à part, chargé avant tout le reste : la CSP n'admet pas de script en ligne écrit à la main.
if (window.top !== window.self) {
	document.documentElement.style.setProperty('display', 'none', 'important');
	window.stop();
}
