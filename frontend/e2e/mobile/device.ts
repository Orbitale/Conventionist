/**
 * Pilotage de l'application sur l'émulateur : installation, démarrage à froid, coupure du réseau et
 * accès à la vue web (débogage à distance, ouvert dans la construction de débogage seulement).
 */
import { execFile } from 'node:child_process';
import { mkdir, writeFile } from 'node:fs/promises';
import { dirname } from 'node:path';
import { promisify } from 'node:util';
import { _android, expect, type AndroidDevice, type Page } from '@playwright/test';

const run = promisify(execFile);
const PACKAGE = 'com.orbitale.conventionist';
const serial = process.env.ANDROID_SERIAL ?? 'emulator-5580';
const apiPort = process.env.API_PORT ?? '8100';

/** Adresse de l'instance de test vue de l'émulateur : `10.0.2.2` désigne la machine hôte. */
export const INSTANCE_URL = `http://10.0.2.2:${apiPort}`;
export const INSTANCE_HOST = `10.0.2.2:${apiPort}`;
/** La même instance sous une AUTRE origine, par un tunnel adb (`adb reverse`). */
export const SECOND_PORT = Number(apiPort) + 1000;
export const SECOND_URL = `http://127.0.0.1:${SECOND_PORT}`;
export const SECOND_HOST = `127.0.0.1:${SECOND_PORT}`;

export async function adb(...args: string[]): Promise<string> {
	const { stdout } = await run('adb', ['-s', serial, ...args], { maxBuffer: 64 * 1024 * 1024 });
	return stdout;
}

export const shell = (command: string) => adb('shell', command);

export class App {
	private constructor(private readonly device: AndroidDevice) {}

	static async connect(): Promise<App> {
		const devices = await _android.devices();
		const device = devices.find((candidate) => candidate.serial() === serial);
		if (!device) throw new Error(`Émulateur ${serial} introuvable : lancer « make test-android ».`);
		device.setDefaultTimeout(60_000);
		return new App(device);
	}

	/** Application neuve : aucune instance, aucun cache, aucun jeton. */
	async install(apk: string): Promise<void> {
		await adb('install', '-r', '-g', apk);
		await shell(`am force-stop ${PACKAGE}`);
		await shell(`pm clear ${PACKAGE}`);
		// Android 17 bloque le réseau local, dont `10.0.2.2` : permission donnée au banc de test (une
		// vraie instance a une adresse publique).
		await shell(`pm grant ${PACKAGE} android.permission.ACCESS_LOCAL_NETWORK`);
		await adb('reverse', `tcp:${SECOND_PORT}`, `tcp:${apiPort}`);
	}

	async stop(): Promise<void> {
		await shell(`am force-stop ${PACKAGE}`);
	}

	/** Démarre l'application (à froid si elle est arrêtée) et rend sa page. */
	async start(): Promise<Page> {
		await shell(`am start -W -n ${PACKAGE}/.MainActivity`);
		return this.page();
	}

	async page(): Promise<Page> {
		// Juste après un arrêt forcé, Playwright connaît encore la vue de l'ancien processus : ne prendre
		// que celle du processus courant.
		const pid = Number((await shell(`pidof ${PACKAGE}`)).trim());
		const current = () => this.device.webViews().find((candidate) => candidate.pid() === pid);
		await expect.poll(() => current() !== undefined, { timeout: 60_000 }).toBe(true);
		const view = current();
		if (!view) throw new Error('Vue web introuvable.');
		const page = await view.page();
		page.setDefaultTimeout(30_000);
		return page;
	}

	/** Coupe Wi-Fi et données mobiles : la vraie coupure, vue par le système et par la coquille. */
	async goOffline(): Promise<void> {
		await shell('svc wifi disable; svc data disable');
	}

	async goOnline(): Promise<void> {
		await shell('svc wifi enable; svc data enable');
		await expect
			.poll(() => shell('ping -c 1 -W 1 10.0.2.2 >/dev/null 2>&1 && echo ok || echo ko'), {
				timeout: 60_000
			})
			.toContain('ok');
	}

	async back(): Promise<void> {
		await shell('input keyevent KEYCODE_BACK');
	}

	/** Activité au premier plan (`paquet/.Activité`). */
	async foreground(): Promise<string> {
		return (
			/topResumedActivity=.*? (\S+\/\S+)/.exec(await shell('dumpsys activity activities'))?.[1] ??
			''
		);
	}

	/** Capture de tout l'écran, barres du système comprises. */
	async screenshot(path: string): Promise<void> {
		const { stdout } = await run('adb', ['-s', serial, 'exec-out', 'screencap', '-p'], {
			encoding: 'buffer',
			maxBuffer: 64 * 1024 * 1024
		});
		await mkdir(dirname(path), { recursive: true });
		await writeFile(path, stdout);
	}

	/** Contenu des fichiers privés de l'application (construction de débogage : `run-as`). */
	async privateFiles(): Promise<{ list: string; text: string }> {
		const list = await shell(`run-as ${PACKAGE} find . -type f`);
		const text = await shell(
			`run-as ${PACKAGE} sh -c 'cat *.json files/*.json no_backup/* shared_prefs/* 2>/dev/null'`
		).catch((error: { stdout?: string }) => error.stdout ?? '');
		return { list, text };
	}

	async close(): Promise<void> {
		await this.device.close();
	}
}
