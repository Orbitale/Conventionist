// Production entry of the web target: `pnpm start:web` (or `node scripts/serve-web.js`).
//
// It starts the adapter-node server of `build-web/` unchanged (PORT, HOST, SOCKET_PATH,
// ADDRESS_HEADER, BODY_SIZE_LIMIT, graceful shutdown...) and adds `X-Content-Type-Options:
// nosniff` to **every** response, including the static files (`/_app/immutable/*`,
// `/theme-init.js`) that adapter-node serves before the SvelteKit `handle` hook runs (N-11). The
// other security headers of the pages are set by `src/hooks.server.ts`.
//
// BUILD_DIR overrides the build directory (default: `build-web` next to this script's parent).
import { fileURLToPath, pathToFileURL } from 'node:url';
import path from 'node:path';

const appDir = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const buildDir = path.resolve(appDir, process.env.BUILD_DIR || 'build-web');

const { server } = await import(pathToFileURL(path.join(buildDir, 'index.js')).href);

// Runs before adapter-node's own listener; values set by the app (`setHeader`, `writeHead`) win.
server.prependListener('request', (_request, response) => {
	response.setHeader('X-Content-Type-Options', 'nosniff');
});
