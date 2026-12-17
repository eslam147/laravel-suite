import { useForm } from '@inertiajs/react';
import { useCallback, useMemo, useState } from 'react';

export class Request {
    defaults() {
        return {};
    }

    rules() {
        return {};
    }

    messages() {
        return {};
    }

    prepare(data) {
        return data;
    }

    validate(data) {
        const rules = this.rules();
        const messages = this.messages();
        const errors = {};

        for (const [field, ruleSpec] of Object.entries(rules)) {
            const ruleList = Array.isArray(ruleSpec)
                ? ruleSpec
                : String(ruleSpec).split('|').filter(Boolean);
            const value = data[field];

            for (const rawRule of ruleList) {
                const [ruleName, ruleParam] = rawRule.split(':');
                const errorMessage = this.#checkRule(
                    field,
                    value,
                    ruleName,
                    ruleParam,
                    messages,
                );

                if (errorMessage) {
                    errors[field] = errorMessage;
                    break;
                }
            }
        }

        return {
            valid: Object.keys(errors).length === 0,
            errors,
        };
    }

    #checkRule(field, value, ruleName, ruleParam, messages) {
        const customKey = `${field}.${ruleName}`;
        const customMessage = messages[customKey] || messages[field];

        switch (ruleName) {
            case 'required': {
                const isEmpty =
                    value === undefined ||
                    value === null ||
                    (typeof value === 'string' && value.trim() === '');
                if (isEmpty) {
                    return customMessage || `The ${field} field is required.`;
                }
                return null;
            }
            case 'email': {
                if (value && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(String(value))) {
                    return (
                        customMessage ||
                        `The ${field} must be a valid email address.`
                    );
                }
                return null;
            }
            case 'min': {
                const min = Number(ruleParam);
                if (
                    value != null &&
                    String(value).length > 0 &&
                    String(value).length < min
                ) {
                    return (
                        customMessage ||
                        `The ${field} must be at least ${min} characters.`
                    );
                }
                return null;
            }
            case 'max': {
                const max = Number(ruleParam);
                if (value != null && String(value).length > max) {
                    return (
                        customMessage ||
                        `The ${field} must not exceed ${max} characters.`
                    );
                }
                return null;
            }
            case 'numeric': {
                if (value !== '' && value != null && Number.isNaN(Number(value))) {
                    return customMessage || `The ${field} must be a number.`;
                }
                return null;
            }
            default:
                return null;
        }
    }
}

/**
 * React hook wrapping Inertia v3 useForm with Request validation & helpers.
 */
export function useRequest(RequestClassOrInstance, initialOverrides = {}) {
    const requestInstance = useMemo(() => {
        if (!RequestClassOrInstance) {
            return new Request();
        }
        return typeof RequestClassOrInstance === 'function'
            ? new RequestClassOrInstance()
            : RequestClassOrInstance;
    }, [RequestClassOrInstance]);

    const initialData = useMemo(
        () => ({
            ...requestInstance.defaults(),
            ...initialOverrides,
        }),
        [requestInstance, initialOverrides],
    );

    const form = useForm(initialData);
    const [clientErrors, setClientErrors] = useState({});

    const mergedErrors = useMemo(
        () => ({
            ...form.errors,
            ...clientErrors,
        }),
        [form.errors, clientErrors],
    );

    const validate = useCallback(() => {
        const result = requestInstance.validate(form.data);
        setClientErrors(result.errors);
        return result.valid;
    }, [requestInstance, form.data]);

    const submit = useCallback(
        (methodOrTarget, urlOrOptions, maybeOptions = {}) => {
            if (!validate()) {
                return false;
            }

            const prepared = requestInstance.prepare(form.data);
            form.transform(() => prepared);

            if (
                methodOrTarget &&
                typeof methodOrTarget === 'object' &&
                methodOrTarget.url
            ) {
                const targetMethod = (
                    methodOrTarget.method || 'post'
                ).toLowerCase();
                return form.submit(
                    targetMethod,
                    methodOrTarget.url,
                    urlOrOptions || {},
                );
            }

            return form.submit(methodOrTarget, urlOrOptions, maybeOptions);
        },
        [validate, requestInstance, form],
    );

    const all = useCallback(() => ({ ...form.data }), [form.data]);

    const only = useCallback(
        (keys = []) => {
            const result = {};
            for (const key of keys) {
                result[key] = form.data[key];
            }
            return result;
        },
        [form.data],
    );

    return {
        ...form,
        errors: mergedErrors,
        validate,
        submit,
        all,
        only,
        setData: (key, value) => {
            if (typeof key === 'string' && clientErrors[key]) {
                setClientErrors((prev) => {
                    const next = { ...prev };
                    delete next[key];
                    return next;
                });
            }
            return form.setData(key, value);
        },
    };
}
