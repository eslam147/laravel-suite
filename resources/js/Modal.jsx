import {
    createContext,
    useCallback,
    useContext,
    useEffect,
    useState,
} from 'react';

const ModalContext = createContext(null);

let globalOpenModal = null;
let globalCloseModal = null;
let modalIdCounter = 0;

/**
 * Open a modal component imperatively from anywhere (Controllers, handlers, etc.).
 */
export function openModal(Component, props = {}, options = {}) {
    if (!globalOpenModal) {
        console.warn(
            '[InertiaFramework] ModalProvider is not mounted. Wrap your app in <ModalProvider>.',
        );
        return null;
    }

    return globalOpenModal(Component, props, options);
}

/**
 * Close an active modal by ID, or close the top-most modal when omitted.
 */
export function closeModal(id) {
    if (globalCloseModal) {
        globalCloseModal(id);
    }
}

/**
 * Alias matching Jquery-Framework's view() helper for opening modal views.
 */
export function view(Component, props = {}, options = {}) {
    return openModal(Component, props, options);
}

export function ModalProvider({ children }) {
    const [modals, setModals] = useState([]);

    const open = useCallback((Component, props = {}, options = {}) => {
        const id = options.id || `inertia-modal-${++modalIdCounter}`;
        setModals((prev) => [
            ...prev.filter((m) => m.id !== id),
            { id, Component, props, options },
        ]);
        return id;
    }, []);

    const close = useCallback((id) => {
        setModals((prev) => {
            if (!id) {
                return prev.slice(0, -1);
            }
            return prev.filter((m) => m.id !== id);
        });
    }, []);

    const closeAll = useCallback(() => {
        setModals([]);
    }, []);

    useEffect(() => {
        globalOpenModal = open;
        globalCloseModal = close;

        return () => {
            globalOpenModal = null;
            globalCloseModal = null;
        };
    }, [open, close]);

    useEffect(() => {
        if (modals.length === 0) {
            return undefined;
        }

        const handleKeyDown = (event) => {
            if (event.key === 'Escape') {
                close();
            }
        };

        window.addEventListener('keydown', handleKeyDown);
        return () => window.removeEventListener('keydown', handleKeyDown);
    }, [modals.length, close]);

    return (
        <ModalContext.Provider
            value={{ modals, openModal: open, closeModal: close, closeAll }}
        >
            {children}

            {modals.map(({ id, Component, props, options }) => (
                <div
                    key={id}
                    role="dialog"
                    aria-modal="true"
                    className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4 backdrop-blur-xs"
                    onClick={() => {
                        if (options.closeOnBackdrop !== false) {
                            close(id);
                        }
                    }}
                >
                    <div
                        className={
                            options.className ||
                            'relative max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-xl border bg-background p-6 text-foreground shadow-xl'
                        }
                        onClick={(event) => event.stopPropagation()}
                    >
                        <Component
                            {...props}
                            modalId={id}
                            close={() => close(id)}
                        />
                    </div>
                </div>
            ))}
        </ModalContext.Provider>
    );
}

export function useModal() {
    const context = useContext(ModalContext);
    if (!context) {
        throw new Error('useModal must be used inside a <ModalProvider>.');
    }
    return context;
}
