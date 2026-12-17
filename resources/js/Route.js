import { router } from '@inertiajs/react';

/**
 * Normalize either a plain URL string or a Wayfinder route object { url, method }.
 */
function resolveTarget(target, defaultMethod = 'get') {
    if (typeof target === 'string') {
        return { url: target, method: defaultMethod };
    }

    if (target && typeof target === 'object' && target.url) {
        return {
            url: target.url,
            method: (target.method || defaultMethod).toLowerCase(),
        };
    }

    throw new Error(
        'Route target must be a URL string or a Wayfinder route object.',
    );
}

function joinPaths(prefix, path) {
    const cleanPrefix = String(prefix || '').replace(/^\/+|\/+$/g, '');
    const cleanPath = String(path || '').replace(/^\/+|\/+$/g, '');
    const combined = [cleanPrefix, cleanPath].filter(Boolean).join('/');
    return `/${combined}`;
}

function isControllerAction(arg) {
    return (
        Array.isArray(arg) &&
        arg.length === 2 &&
        typeof arg[0] === 'function' &&
        typeof arg[1] === 'string'
    );
}

function executeMethod(method, target, data = {}, options = {}, prefix = '') {
    const resolved = resolveTarget(target, method);
    const url = prefix ? joinPaths(prefix, resolved.url) : resolved.url;

    if (method === 'get') {
        return router.get(url, data, options);
    }

    return router[method](url, data, options);
}

function matchPath(pattern, actualPath) {
    const patternParts = pattern.replace(/^\/+|\/+$/g, '').split('/').filter(Boolean);
    const actualParts = actualPath.replace(/^\/+|\/+$/g, '').split('/').filter(Boolean);

    if (patternParts.length !== actualParts.length) {
        return null;
    }

    const params = [];
    for (let i = 0; i < patternParts.length; i++) {
        const part = patternParts[i];
        if (part.startsWith(':') || (part.startsWith('{') && part.endsWith('}'))) {
            params.push(actualParts[i]);
        } else if (part !== actualParts[i]) {
            return null;
        }
    }

    return params;
}

export class Route {
    static #prefix = '';
    static #registry = [];

    static #registerOrExecute(method, target, dataOrAction = {}, options = {}) {
        if (isControllerAction(dataOrAction)) {
            const fullPath = Route.#prefix
                ? joinPaths(Route.#prefix, target)
                : joinPaths('', target);

            const entry = {
                method: method.toUpperCase(),
                path: fullPath,
                controller: dataOrAction[0],
                action: dataOrAction[1],
            };

            Route.#registry = [
                ...Route.#registry.filter(
                    (r) => !(r.method === entry.method && r.path === entry.path),
                ),
                entry,
            ];

            return entry;
        }

        return executeMethod(method, target, dataOrAction, options, Route.#prefix);
    }

    static get(target, dataOrAction = {}, options = {}) {
        return Route.#registerOrExecute('get', target, dataOrAction, options);
    }

    static post(target, dataOrAction = {}, options = {}) {
        return Route.#registerOrExecute('post', target, dataOrAction, options);
    }

    static put(target, dataOrAction = {}, options = {}) {
        return Route.#registerOrExecute('put', target, dataOrAction, options);
    }

    static patch(target, dataOrAction = {}, options = {}) {
        return Route.#registerOrExecute('patch', target, dataOrAction, options);
    }

    static delete(target, dataOrAction = {}, options = {}) {
        return Route.#registerOrExecute('delete', target, dataOrAction, options);
    }

    static visit(target, options = {}) {
        const resolved = resolveTarget(target, options.method || 'get');
        const url = Route.#prefix
            ? joinPaths(Route.#prefix, resolved.url)
            : resolved.url;

        return router.visit(url, {
            method: resolved.method,
            ...options,
        });
    }

    static group({ prefix = '' } = {}, callback) {
        const previousPrefix = Route.#prefix;
        Route.#prefix = joinPaths(previousPrefix, prefix);

        try {
            return callback(Route);
        } finally {
            Route.#prefix = previousPrefix;
        }
    }

    static dispatch(method, path, ...args) {
        const upperMethod = String(method || 'get').toUpperCase();
        const normalizedPath = joinPaths('', path);

        for (const route of Route.#registry) {
            if (route.method !== upperMethod) {
                continue;
            }

            const params = matchPath(route.path, normalizedPath);
            if (params !== null) {
                const instance = new route.controller();
                if (typeof instance[route.action] !== 'function') {
                    throw new Error(
                        `Method "${route.action}" does not exist on ${route.controller.name}.`,
                    );
                }

                return instance[route.action](...params, ...args);
            }
        }

        throw new Error(`No route matched [${upperMethod}] ${normalizedPath}.`);
    }

    static run(path, ...args) {
        return Route.dispatch('get', path, ...args);
    }

    static routes() {
        return [...Route.#registry];
    }

    static clear() {
        Route.#registry = [];
    }
}
