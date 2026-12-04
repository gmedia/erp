import { execFileSync } from 'node:child_process';
import { existsSync } from 'node:fs';

const SAIL_BINARY_PATH = 'vendor/bin/sail';

export type CommandRunner = {
    command: string;
    baseArgs: string[];
    label: string;
};

export function tryLocalPhpBinary(): string | null {
    const candidates = [
        process.env.PLAYWRIGHT_PHP_BINARY,
        process.env.PHP_BINARY,
        'php',
        '/usr/bin/php',
        '/usr/local/bin/php',
    ].filter((candidate): candidate is string =>
        Boolean(candidate && candidate.trim()),
    );

    for (const candidate of candidates) {
        try {
            execFileSync(candidate, ['-v'], {
                stdio: 'ignore',
            });

            return candidate;
        } catch {
            // Try the next candidate.
        }
    }

    return null;
}

/**
 * Satu-satunya sumber resolver artisan untuk Playwright (global-setup dan
 * fixture per-modul). PLAYWRIGHT_USE_SAIL=1 memaksa Sail: PHP host tidak bisa
 * meresolve host Docker (mis. `mariadb`).
 */
export function resolveArtisanRunner(): CommandRunner {
    const forceSail = process.env.PLAYWRIGHT_USE_SAIL === '1';

    if (!forceSail) {
        const phpBinary = tryLocalPhpBinary();
        if (phpBinary) {
            return {
                command: phpBinary,
                baseArgs: ['artisan'],
                label: `local PHP (${phpBinary})`,
            };
        }
    }

    if (existsSync(SAIL_BINARY_PATH)) {
        return {
            command: SAIL_BINARY_PATH.startsWith('/')
                ? SAIL_BINARY_PATH
                : `./${SAIL_BINARY_PATH}`,
            baseArgs: ['artisan'],
            label: 'Sail (./vendor/bin/sail)',
        };
    }

    throw new Error(
        'Unable to resolve artisan runner. Install PHP locally, set PLAYWRIGHT_PHP_BINARY/PHP_BINARY, ' +
            'or ensure vendor/bin/sail exists (run `composer install`).',
    );
}
