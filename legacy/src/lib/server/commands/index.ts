import { commands, type CommandRegistry } from '#lib/backend/commands/index.ts';
import { authCommands } from './auth.ts';
import { userCommands } from './users.ts';

/**
 * Registry of the web endpoint: every shared command plus the web-only ones that need Node
 * (password hashing, e-mails). Never imported by browser code.
 */
export const serverCommands: CommandRegistry = {
	...commands,
	...authCommands,
	...userCommands
};
