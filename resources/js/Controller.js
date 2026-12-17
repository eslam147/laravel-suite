import { useCallback, useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import { openModal, closeModal } from './Modal';
import { Route } from './Route';

export class Controller {
    constructor(context = {}) {
        this.context = context;
    }

    visit(target, options = {}) {
        return Route.visit(target, options);
    }

    get(target, data = {}, options = {}) {
        return Route.get(target, data, options);
    }

    post(target, data = {}, options = {}) {
        return Route.post(target, data, options);
    }

    put(target, data = {}, options = {}) {
        return Route.put(target, data, options);
    }

    patch(target, data = {}, options = {}) {
        return Route.patch(target, data, options);
    }

    delete(target, data = {}, options = {}) {
        return Route.delete(target, data, options);
    }

    reload(options = {}) {
        return router.reload(options);
    }

    modal(component, props = {}, options = {}) {
        return openModal(component, props, options);
    }

    closeModal(id) {
        return closeModal(id);
    }
}

/**
 * React hook to instantiate a Controller class and track Inertia action state.
 */
export function useController(ControllerClass, context = {}) {
    const [processing, setProcessing] = useState(false);

    const controller = useMemo(
        () => new ControllerClass(context),
        [ControllerClass, context],
    );

    const call = useCallback(
        async (methodName, ...args) => {
            if (typeof controller[methodName] !== 'function') {
                throw new Error(
                    `Method "${methodName}" does not exist on ${ControllerClass.name}.`,
                );
            }

            setProcessing(true);
            try {
                return await controller[methodName](...args);
            } finally {
                setProcessing(false);
            }
        },
        [controller, ControllerClass],
    );

    return {
        controller,
        processing,
        call,
    };
}
