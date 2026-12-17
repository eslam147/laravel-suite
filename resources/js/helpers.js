import { Route } from './Route';

const FLASH_STORAGE_KEY = '__inertia_framework_flash__';

class RedirectResponse {
    #target;
    #options;
    #flash = {};
    #dispatched = false;

    constructor(target, options = {}) {
        this.#target = target;
        this.#options = options;

        queueMicrotask(() => {
            this.#dispatch();
        });
    }

    with(keyOrObject, value) {
        if (keyOrObject && typeof keyOrObject === 'object') {
            Object.assign(this.#flash, keyOrObject);
        } else if (typeof keyOrObject === 'string') {
            this.#flash[keyOrObject] = value;
        }
        return this;
    }

    #dispatch() {
        if (this.#dispatched) {
            return;
        }
        this.#dispatched = true;

        if (
            typeof window !== 'undefined' &&
            Object.keys(this.#flash).length > 0
        ) {
            try {
                window.sessionStorage.setItem(
                    FLASH_STORAGE_KEY,
                    JSON.stringify(this.#flash),
                );
            } catch {
                // Ignore storage quota errors
            }
        }

        return Route.visit(this.#target, {
            ...this.#options,
            data: {
                ...(this.#options.data || {}),
                ...this.#flash,
            },
        });
    }
}

/**
 * Redirect / navigate to a URL string or Wayfinder route object with optional chainable .with().
 * Example: return redirect(home()).with('success', 'تم بنجاح');
 */
export function redirect(target, options = {}) {
    return new RedirectResponse(target, options);
}

/**
 * Read and optionally clear flash data passed via redirect().with().
 */
export function flash(key = null, consume = false) {
    if (typeof window === 'undefined') {
        return key ? undefined : {};
    }

    try {
        const raw = window.sessionStorage.getItem(FLASH_STORAGE_KEY);
        const data = raw ? JSON.parse(raw) : {};
        if (consume) {
            window.sessionStorage.removeItem(FLASH_STORAGE_KEY);
        }
        return key ? data[key] : data;
    } catch {
        return key ? undefined : {};
    }
}

/**
 * Build a props object from a shorthand object or key/value pairs (Laravel compact() style).
 * Example: compact({ id, name }) -> { id, name }
 */
export function compact(...args) {
    if (args.length === 1 && args[0] && typeof args[0] === 'object') {
        return { ...args[0] };
    }

    const result = {};
    for (const arg of args) {
        if (arg && typeof arg === 'object') {
            Object.assign(result, arg);
        }
    }
    return result;
}
