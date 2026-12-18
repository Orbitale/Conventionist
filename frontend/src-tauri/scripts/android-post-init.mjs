#!/usr/bin/env node
// À lancer après `tauri android init` (le projet `gen/android` est régénéré, donc non versionné).
//
// 1. Copie les sources Kotlin de `android/` : zones sûres de l'écran et clavier (MainActivity),
//    partage et impression (DevicePlugin).
// 2. Demande `ACCESS_NETWORK_STATE` : sans elle, `navigator.onLine` vaut toujours vrai dans la vue
//    web, et le bandeau hors ligne n'apparaîtrait qu'après le délai d'une requête (FS HL-03).
// 3. Désactive toute sauvegarde et tout transfert d'appareil des données de l'application (SEC-11,
// SEC-15) : le jeton vit déjà dans `no_backup/`, que le système n'exporte jamais ; ceci protège en
// plus le cache hors ligne de la vue web (IndexedDB), qui contient des données personnelles.
// Idempotent.

import { copyFile, mkdir, readFile, readdir, writeFile } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const main = join(root, 'gen/android/app/src/main');
const manifestPath = join(main, 'AndroidManifest.xml');
const rulesPath = join(main, 'res/xml/data_extraction_rules.xml');

const domains = ['root', 'file', 'database', 'sharedpref', 'external'];
const excludes = domains.map((d) => `        <exclude domain="${d}" path="." />`).join('\n');
const rules = `<?xml version="1.0" encoding="utf-8"?>
<!-- Écrit par scripts/android-post-init.mjs : rien ne quitte l'appareil (SEC-11, SEC-15). -->
<data-extraction-rules>
    <cloud-backup>
${excludes}
    </cloud-backup>
    <device-transfer>
${excludes}
    </device-transfer>
</data-extraction-rules>
`;

let manifest;
try {
	manifest = await readFile(manifestPath, 'utf8');
} catch {
	console.error(`android-post-init : ${manifestPath} introuvable — lancer « tauri android init ».`);
	process.exit(1);
}

const networkState = '<uses-permission android:name="android.permission.ACCESS_NETWORK_STATE" />';
if (!manifest.includes('android.permission.ACCESS_NETWORK_STATE')) {
	manifest = manifest.replace(/<application\b/, `${networkState}\n\n    <application`);
	await writeFile(manifestPath, manifest);
	console.log('android-post-init : permission ACCESS_NETWORK_STATE ajoutée.');
}

const attributes = [
	'android:allowBackup="false"',
	'android:fullBackupContent="false"',
	'android:dataExtractionRules="@xml/data_extraction_rules"'
];
if (!manifest.includes('android:allowBackup=')) {
	if (!/<application\b/.test(manifest)) {
		console.error('android-post-init : balise <application> introuvable dans le manifeste.');
		process.exit(1);
	}
	const indent = '\n        ';
	manifest = manifest.replace(/<application\b/, `<application${indent}${attributes.join(indent)}`);
	await writeFile(manifestPath, manifest);
	console.log('android-post-init : sauvegardes désactivées dans AndroidManifest.xml.');
} else if (!attributes.every((attribute) => manifest.includes(attribute))) {
	console.error(
		'android-post-init : android:allowBackup est déjà défini autrement — vérifier le manifeste.'
	);
	process.exit(1);
} else {
	console.log('android-post-init : manifeste déjà à jour.');
}

await mkdir(dirname(rulesPath), { recursive: true });
await writeFile(rulesPath, rules);

const kotlin = join(main, 'java/com/orbitale/conventionist');
for (const file of await readdir(join(root, 'android'))) {
	if (file.endsWith('.kt')) await copyFile(join(root, 'android', file), join(kotlin, file));
}
console.log('android-post-init : sources Kotlin copiées.');
