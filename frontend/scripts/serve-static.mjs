// Sert le site statique construit (`build/`) comme le fait l'image de production (docker/php/Caddyfile) :
// fichiers statiques, page de repli 200.html pour toute autre URL, et `/api` relayé vers le backend
// (origine unique). Utilisé par `pnpm preview` et par les tests de bout en bout.
//
// Variables : PREVIEW_PORT (défaut 4200), API_URL (défaut http://127.0.0.1:8100), BUILD_DIR (défaut build).
import { createReadStream, existsSync, statSync } from 'node:fs';
import { createServer, request as httpRequest } from 'node:http';
import { extname, join, normalize, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(
	fileURLToPath(new URL('..', import.meta.url)),
	process.env.BUILD_DIR ?? 'build'
);
const port = Number(process.env.PREVIEW_PORT ?? 4200);
const api = new URL(process.env.API_URL ?? 'http://127.0.0.1:8100');
const fallback = join(root, '200.html');

const TYPES = {
	'.html': 'text/html; charset=utf-8',
	'.js': 'text/javascript; charset=utf-8',
	'.mjs': 'text/javascript; charset=utf-8',
	'.css': 'text/css; charset=utf-8',
	'.json': 'application/json',
	'.svg': 'image/svg+xml',
	'.png': 'image/png',
	'.jpg': 'image/jpeg',
	'.webp': 'image/webp',
	'.ico': 'image/x-icon',
	'.woff': 'font/woff',
	'.woff2': 'font/woff2',
	'.txt': 'text/plain; charset=utf-8',
	'.map': 'application/json',
	'.wasm': 'application/wasm'
};

if (!existsSync(fallback)) {
	console.error(`Page de repli introuvable : ${fallback}. Lancez d'abord « pnpm build ».`);
	process.exit(1);
}

function proxyToApi(req, res) {
	const upstream = httpRequest(
		{
			hostname: api.hostname,
			port: api.port,
			path: req.url,
			method: req.method,
			headers: {
				...req.headers,
				'x-forwarded-host': req.headers.host ?? '',
				'x-forwarded-proto': 'http'
			}
		},
		(response) => {
			res.writeHead(response.statusCode ?? 502, response.headers);
			response.pipe(res);
		}
	);
	upstream.on('error', () => {
		res.writeHead(502, { 'content-type': 'application/problem+json' });
		res.end(JSON.stringify({ status: 502, title: 'API injoignable' }));
	});
	req.pipe(upstream);
}

function sendFile(res, file, status = 200) {
	const immutable = file.includes(`${sep}_app${sep}immutable${sep}`);
	res.writeHead(status, {
		'content-type': TYPES[extname(file)] ?? 'application/octet-stream',
		'cache-control': immutable ? 'public, max-age=31536000, immutable' : 'no-cache'
	});
	createReadStream(file).pipe(res);
}

createServer((req, res) => {
	const { pathname } = new URL(req.url ?? '/', 'http://localhost');

	if (pathname === '/api' || pathname.startsWith('/api/')) {
		proxyToApi(req, res);
		return;
	}

	if (req.method !== 'GET' && req.method !== 'HEAD') {
		res.writeHead(405).end();
		return;
	}

	let decoded;
	try {
		decoded = decodeURIComponent(pathname);
	} catch {
		res.writeHead(400).end();
		return;
	}

	const file = normalize(join(root, decoded));
	if (file !== root && !file.startsWith(root + sep)) {
		res.writeHead(403).end();
		return;
	}

	if (existsSync(file) && statSync(file).isFile()) {
		sendFile(res, file);
		return;
	}

	// Application monopage : toute URL inconnue reçoit la page de repli, avec le statut 200.
	sendFile(res, fallback);
}).listen(port, '127.0.0.1', () => {
	console.log(`Site statique : http://127.0.0.1:${port} (API : ${api.origin})`);
});
