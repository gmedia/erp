import { build } from 'esbuild';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { after, before, beforeEach, describe, it } from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const outDir = mkdtempSync(join(tmpdir(), 'push-notifications-'));
const entryOut = join(outDir, 'push-notifications.mjs');

const STUBS = {
    '@/lib/axios': `
        export default {
            post: async (url, body) => {
                globalThis.__pushTest.posts.push({ url, body });
                if (globalThis.__pushTest.postFails) {
                    throw new Error('network fail');
                }
                return { data: {} };
            },
        };
    `,
    sonner: `
        export const toast = {
            success: (m) => globalThis.__pushTest.toasts.push(['success', m]),
            error: (m) => globalThis.__pushTest.toasts.push(['error', m]),
            info: (m) => globalThis.__pushTest.toasts.push(['info', m]),
        };
    `,
    '@/utils/errorHandling': `
        export const translateRegistered = (_key, fallback) => fallback;
    `,
    '@capacitor/core': `
        export const Capacitor = {
            isNativePlatform: () => globalThis.__pushTest.native,
            getPlatform: () => globalThis.__pushTest.platform,
        };
    `,
    '@capacitor/push-notifications': `
        export const PushNotifications = {
            checkPermissions: async () => ({ receive: globalThis.__pushTest.permission }),
            requestPermissions: async () => ({ receive: globalThis.__pushTest.permission }),
            addListener: async (event, cb) => {
                globalThis.__pushTest.addListenerEvents.push(event);
                globalThis.__pushTest.handlers[event] = cb;
                return { remove: async () => {} };
            },
            createChannel: async (channel) => {
                globalThis.__pushTest.channels.push(channel);
            },
            register: async () => {
                globalThis.__pushTest.registerCount += 1;
            },
        };
    `,
};

const stubPlugin = {
    name: 'push-stubs',
    setup(pluginBuild) {
        pluginBuild.onResolve({ filter: /.*/ }, (args) => {
            if (Object.prototype.hasOwnProperty.call(STUBS, args.path)) {
                return { path: args.path, namespace: 'push-stub' };
            }
            return undefined;
        });
        pluginBuild.onLoad(
            { filter: /.*/, namespace: 'push-stub' },
            (args) => ({
                contents: STUBS[args.path],
                loader: 'js',
            }),
        );
    },
};

let importCounter = 0;

async function freshModule() {
    importCounter += 1;
    const url = pathToFileURL(entryOut).href + `?run=${importCounter}`;
    return import(url);
}

function resetState() {
    globalThis.__pushTest = {
        native: true,
        platform: 'android',
        permission: 'granted',
        postFails: false,
        addListenerEvents: [],
        handlers: {},
        channels: [],
        registerCount: 0,
        posts: [],
        toasts: [],
        pushedUrls: [],
        dispatchedEvents: [],
    };
}

before(async () => {
    await build({
        absWorkingDir: root,
        entryPoints: {
            'push-notifications': 'resources/js/lib/push-notifications.ts',
        },
        outfile: entryOut,
        bundle: true,
        format: 'esm',
        platform: 'node',
        target: 'node20',
        plugins: [stubPlugin],
        logLevel: 'silent',
    });

    Object.defineProperty(globalThis, 'PopStateEvent', {
        configurable: true,
        writable: true,
        value: class PopStateEvent {
            constructor(type) {
                this.type = type;
            }
        },
    });
    Object.defineProperty(globalThis, 'history', {
        configurable: true,
        writable: true,
        value: {
            pushState: (_state, _title, url) => {
                globalThis.__pushTest.pushedUrls.push(String(url));
            },
        },
    });
    Object.defineProperty(globalThis, 'dispatchEvent', {
        configurable: true,
        writable: true,
        value: (ev) => {
            globalThis.__pushTest.dispatchedEvents.push(ev.type);
            return true;
        },
    });
});

beforeEach(() => {
    resetState();
});

after(() => {
    rmSync(outDir, { recursive: true, force: true });
});

describe('push-notifications client registration & navigation guards', () => {
    it('returns unsupported on non-native platforms without touching PushNotifications', async () => {
        globalThis.__pushTest.native = false;
        const mod = await freshModule();
        const res = await mod.enablePushNotifications();
        assert.equal(res, 'unsupported');
        assert.equal(globalThis.__pushTest.addListenerEvents.length, 0);
        assert.equal(globalThis.__pushTest.registerCount, 0);
        assert.equal(globalThis.__pushTest.channels.length, 0);
    });

    it('returns denied and skips listeners/channels when permission is denied', async () => {
        globalThis.__pushTest.permission = 'denied';
        const mod = await freshModule();
        const res = await mod.enablePushNotifications();
        assert.equal(res, 'denied');
        assert.equal(globalThis.__pushTest.addListenerEvents.length, 0);
        assert.equal(globalThis.__pushTest.registerCount, 0);
        assert.equal(globalThis.__pushTest.channels.length, 0);
    });

    it('attaches each listener only once across repeated enable calls and creates default channel', async () => {
        const mod = await freshModule();
        const r1 = await mod.enablePushNotifications();
        const r2 = await mod.enablePushNotifications();

        assert.equal(r1, 'registered');
        assert.equal(r2, 'registered');
        assert.equal(globalThis.__pushTest.addListenerEvents.length, 4);
        assert.deepEqual(
            [...new Set(globalThis.__pushTest.addListenerEvents)].sort(),
            [
                'pushNotificationActionPerformed',
                'pushNotificationReceived',
                'registration',
                'registrationError',
            ].sort(),
        );
        assert.equal(globalThis.__pushTest.registerCount, 2);
        assert.equal(globalThis.__pushTest.channels.length, 2);
        assert.ok(
            globalThis.__pushTest.channels.every((c) => c.id === 'default'),
        );

        await globalThis.__pushTest.handlers.registration({
            value: 'tok-abc-123',
        });
        assert.deepEqual(globalThis.__pushTest.posts, [
            {
                url: '/api/device-tokens',
                body: { token: 'tok-abc-123', platform: 'android' },
            },
        ]);
        assert.ok(
            globalThis.__pushTest.toasts.some(
                ([type, msg]) =>
                    type === 'success' && msg === 'Push notifications enabled.',
            ),
        );
    });

    it('shows register_device_failed toast when token upload to backend fails', async () => {
        globalThis.__pushTest.postFails = true;
        const mod = await freshModule();
        await mod.enablePushNotifications();
        await globalThis.__pushTest.handlers.registration({
            value: 'tok-fail',
        });

        assert.ok(
            globalThis.__pushTest.toasts.some(
                ([type, msg]) =>
                    type === 'error' &&
                    msg === 'Failed to register this device.',
            ),
        );
    });

    it('navigates only to internal target_url paths and ignores external/empty targets', async () => {
        const mod = await freshModule();
        await mod.enablePushNotifications();
        const fire = (data) =>
            globalThis.__pushTest.handlers['pushNotificationActionPerformed']({
                notification: { data },
            });

        fire({ target_url: '/assistant' });
        fire({ target_url: '/reports/balance-sheet?tab=summary' });
        fire({ target_url: 'https://contoh.example.com/redirect' });
        fire({ target_url: 'javascript:alert(1)' });
        fire({ target_url: '' });
        fire({});
        fire({ target_url: 123 });

        assert.deepEqual(globalThis.__pushTest.pushedUrls, [
            '/assistant',
            '/reports/balance-sheet?tab=summary',
        ]);
        assert.deepEqual(globalThis.__pushTest.dispatchedEvents, [
            'popstate',
            'popstate',
        ]);
    });
});
