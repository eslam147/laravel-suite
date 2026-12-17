/**
 * Resolve a nested property (dot notation) or callback from an item.
 */
function resolveValue(item, keyOrCallback) {
    if (typeof keyOrCallback === 'function') {
        return keyOrCallback(item);
    }

    if (item == null || typeof keyOrCallback !== 'string') {
        return undefined;
    }

    if (Object.prototype.hasOwnProperty.call(item, keyOrCallback)) {
        return item[keyOrCallback];
    }

    return keyOrCallback
        .split('.')
        .reduce((acc, part) => (acc == null ? undefined : acc[part]), item);
}

/**
 * Compare two values for where() operators.
 */
function compareValues(actual, operator, expected) {
    switch (operator) {
        case '===':
            return actual === expected;
        case '==':
        case '=':
            return actual == expected;
        case '!==':
            return actual !== expected;
        case '!=':
        case '<>':
            return actual != expected;
        case '>':
            return actual > expected;
        case '>=':
            return actual >= expected;
        case '<':
            return actual < expected;
        case '<=':
            return actual <= expected;
        case 'like':
            return String(actual ?? '')
                .toLowerCase()
                .includes(String(expected ?? '').toLowerCase());
        default:
            return actual === expected;
    }
}

export class Collection {
    constructor(items = []) {
        if (items instanceof Collection) {
            this.items = [...items.items];
        } else if (Array.isArray(items)) {
            this.items = [...items];
        } else if (items && typeof items === 'object') {
            this.items = Object.values(items);
        } else {
            this.items = [];
        }
    }

    // --- Filtering ---

    where(key, operatorOrValue, value) {
        const hasOperator = arguments.length === 3;
        const operator = hasOperator ? operatorOrValue : '===';
        const target = hasOperator ? value : operatorOrValue;

        return new Collection(
            this.items.filter((item) =>
                compareValues(resolveValue(item, key), operator, target),
            ),
        );
    }

    whereIn(key, values = []) {
        const list = Array.isArray(values) ? values : [...values];

        return new Collection(
            this.items.filter((item) => list.includes(resolveValue(item, key))),
        );
    }

    whereNotIn(key, values = []) {
        const list = Array.isArray(values) ? values : [...values];

        return new Collection(
            this.items.filter(
                (item) => !list.includes(resolveValue(item, key)),
            ),
        );
    }

    whereNull(key) {
        return new Collection(
            this.items.filter((item) => resolveValue(item, key) == null),
        );
    }

    whereNotNull(key) {
        return new Collection(
            this.items.filter((item) => resolveValue(item, key) != null),
        );
    }

    whereHas(relation, callback) {
        return new Collection(
            this.items.filter((item) => {
                const related = collect(resolveValue(item, relation) ?? []);
                if (!callback) {
                    return related.isNotEmpty();
                }

                const result = callback(related);
                return result instanceof Collection
                    ? result.isNotEmpty()
                    : Boolean(result);
            }),
        );
    }

    whereDoesntHave(relation, callback) {
        return new Collection(
            this.items.filter((item) => {
                const related = collect(resolveValue(item, relation) ?? []);
                if (!callback) {
                    return related.isEmpty();
                }

                const result = callback(related);
                return result instanceof Collection
                    ? result.isEmpty()
                    : !result;
            }),
        );
    }

    filter(callback) {
        return new Collection(
            callback
                ? this.items.filter(callback)
                : this.items.filter(Boolean),
        );
    }

    reject(callback) {
        return new Collection(
            this.items.filter((item, index) => !callback(item, index)),
        );
    }

    // --- Transformation ---

    map(callback) {
        return new Collection(this.items.map(callback));
    }

    pluck(key) {
        return new Collection(
            this.items.map((item) => resolveValue(item, key)),
        );
    }

    select(keys = []) {
        return new Collection(
            this.items.map((item) => {
                const selected = {};
                for (const key of keys) {
                    selected[key] = resolveValue(item, key);
                }
                return selected;
            }),
        );
    }

    flatten(depth = Infinity) {
        return new Collection(this.items.flat(depth));
    }

    collapse() {
        const result = [];
        for (const item of this.items) {
            if (item instanceof Collection) {
                result.push(...item.items);
            } else if (Array.isArray(item)) {
                result.push(...item);
            }
        }
        return new Collection(result);
    }

    reduce(callback, initialValue) {
        return this.items.reduce(callback, initialValue);
    }

    // --- Grouping & Sorting ---

    groupBy(keyOrCallback) {
        const grouped = {};
        for (const item of this.items) {
            const groupKey = String(resolveValue(item, keyOrCallback));
            if (!grouped[groupKey]) {
                grouped[groupKey] = [];
            }
            grouped[groupKey].push(item);
        }
        return grouped;
    }

    sortBy(keyOrCallback, descending = false) {
        const sorted = [...this.items].sort((a, b) => {
            const valA = resolveValue(a, keyOrCallback);
            const valB = resolveValue(b, keyOrCallback);
            if (valA === valB) {
                return 0;
            }
            if (valA == null) {
                return 1;
            }
            if (valB == null) {
                return -1;
            }
            const cmp = valA > valB ? 1 : -1;
            return descending ? -cmp : cmp;
        });
        return new Collection(sorted);
    }

    sortByDesc(keyOrCallback) {
        return this.sortBy(keyOrCallback, true);
    }

    unique(keyOrCallback) {
        const seen = new Set();
        const result = [];
        for (const item of this.items) {
            const val = keyOrCallback
                ? resolveValue(item, keyOrCallback)
                : item;
            if (!seen.has(val)) {
                seen.add(val);
                result.push(item);
            }
        }
        return new Collection(result);
    }

    reverse() {
        return new Collection([...this.items].reverse());
    }

    // --- Joins & Relations ---

    join(otherCollection, localKey, foreignKey, targetKey = 'joined') {
        return this.#performJoin(
            otherCollection,
            localKey,
            foreignKey,
            targetKey,
            false,
        );
    }

    leftJoin(otherCollection, localKey, foreignKey, targetKey = 'joined') {
        return this.#performJoin(
            otherCollection,
            localKey,
            foreignKey,
            targetKey,
            true,
        );
    }

    #performJoin(otherCollection, localKey, foreignKey, targetKey, isLeft) {
        const other = collect(otherCollection).all();
        const result = [];

        for (const item of this.items) {
            const localVal = resolveValue(item, localKey);
            const matches = other.filter(
                (row) => resolveValue(row, foreignKey) === localVal,
            );

            if (matches.length > 0 || isLeft) {
                result.push({
                    ...item,
                    [targetKey]: matches,
                });
            }
        }

        return new Collection(result);
    }

    with(relation, callback) {
        return new Collection(
            this.items.map((item) => {
                const related = collect(resolveValue(item, relation) ?? []);
                const value = callback ? callback(related) : related.all();
                return {
                    ...item,
                    [relation]:
                        value instanceof Collection ? value.all() : value,
                };
            }),
        );
    }

    // --- Aggregates ---

    sum(keyOrCallback) {
        return this.items.reduce((total, item) => {
            const val = keyOrCallback
                ? resolveValue(item, keyOrCallback)
                : item;
            return total + (Number(val) || 0);
        }, 0);
    }

    avg(keyOrCallback) {
        if (this.items.length === 0) {
            return 0;
        }
        return this.sum(keyOrCallback) / this.items.length;
    }

    max(keyOrCallback) {
        if (this.items.length === 0) {
            return undefined;
        }
        const values = keyOrCallback
            ? this.items.map((item) => Number(resolveValue(item, keyOrCallback)))
            : this.items.map(Number);
        return Math.max(...values);
    }

    min(keyOrCallback) {
        if (this.items.length === 0) {
            return undefined;
        }
        const values = keyOrCallback
            ? this.items.map((item) => Number(resolveValue(item, keyOrCallback)))
            : this.items.map(Number);
        return Math.min(...values);
    }

    count() {
        return this.items.length;
    }

    // --- Checking ---

    isEmpty() {
        return this.items.length === 0;
    }

    isNotEmpty() {
        return this.items.length > 0;
    }

    contains(valueOrKey, value) {
        if (arguments.length === 2) {
            return this.items.some(
                (item) => resolveValue(item, valueOrKey) === value,
            );
        }
        if (typeof valueOrKey === 'function') {
            return this.items.some(valueOrKey);
        }
        return this.items.includes(valueOrKey);
    }

    every(callback) {
        return this.items.every(callback);
    }

    some(callback) {
        return this.items.some(callback);
    }

    // --- Utilities ---

    first(callback) {
        if (callback) {
            return this.items.find(callback);
        }
        return this.items[0];
    }

    last(callback) {
        if (callback) {
            for (let i = this.items.length - 1; i >= 0; i--) {
                if (callback(this.items[i], i)) {
                    return this.items[i];
                }
            }
            return undefined;
        }
        return this.items[this.items.length - 1];
    }

    get(index, defaultValue = undefined) {
        return index >= 0 && index < this.items.length
            ? this.items[index]
            : defaultValue;
    }

    chunk(size) {
        if (size <= 0) {
            return new Collection([]);
        }
        const chunks = [];
        for (let i = 0; i < this.items.length; i += size) {
            chunks.push(this.items.slice(i, i + size));
        }
        return new Collection(chunks);
    }

    merge(other) {
        const otherItems =
            other instanceof Collection
                ? other.items
                : Array.isArray(other)
                  ? other
                  : [other];
        return new Collection([...this.items, ...otherItems]);
    }

    all() {
        return [...this.items];
    }

    toArray() {
        return this.all();
    }

    dd() {
        return dd(this.items);
    }
}

function escapeHtml(str) {
    return str
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');
}

function renderJsonTreeHtml(value, keyName = null, isLast = true) {
    const comma = isLast ? '' : '<span class="punct">,</span>';
    const keyHtml =
        keyName !== null
            ? `<span class="key">"${escapeHtml(String(keyName))}"</span><span class="punct">: </span>`
            : '';

    if (value === null) {
        return `<div class="leaf">${keyHtml}<span class="bool">null</span>${comma}</div>`;
    }

    if (typeof value === 'boolean') {
        return `<div class="leaf">${keyHtml}<span class="bool">${value}</span>${comma}</div>`;
    }

    if (typeof value === 'number') {
        return `<div class="leaf">${keyHtml}<span class="num">${value}</span>${comma}</div>`;
    }

    if (typeof value === 'string') {
        return `<div class="leaf">${keyHtml}<span class="str">"${escapeHtml(value)}"</span>${comma}</div>`;
    }

    if (Array.isArray(value)) {
        if (value.length === 0) {
            return `<div class="leaf">${keyHtml}<span class="punct">[]</span>${comma}</div>`;
        }

        const children = value
            .map((item, idx) =>
                renderJsonTreeHtml(item, null, idx === value.length - 1),
            )
            .join('');

        return `<details open class="node">
            <summary>${keyHtml}<span class="punct">[</span><span class="meta"> ${value.length} items </span></summary>
            <div class="children">${children}</div>
            <div class="close-line"><span class="punct">]</span>${comma}</div>
        </details>`;
    }

    if (typeof value === 'object') {
        const entries = Object.entries(value);
        if (entries.length === 0) {
            return `<div class="leaf">${keyHtml}<span class="punct">{}</span>${comma}</div>`;
        }

        const children = entries
            .map(([k, v], idx) =>
                renderJsonTreeHtml(v, k, idx === entries.length - 1),
            )
            .join('');

        return `<details open class="node">
            <summary>${keyHtml}<span class="punct">{</span><span class="meta"> ${entries.length} keys </span></summary>
            <div class="children">${children}</div>
            <div class="close-line"><span class="punct">}</span>${comma}</div>
        </details>`;
    }

    return `<div class="leaf">${keyHtml}<span class="str">${escapeHtml(String(value))}</span>${comma}</div>`;
}

export function dd(...args) {
    const payload = args.length <= 1 ? args[0] : args;

    console.group('dd()');
    if (Array.isArray(payload)) {
        console.table(payload);
    }
    console.log(payload);
    console.groupEnd();

    if (typeof window !== 'undefined') {
        const win = window.open('', '_blank', 'width=920,height=680');
        if (win) {
            const treeHtml = renderJsonTreeHtml(payload);

            win.document.write(`<!doctype html>
<html>
<head>
<meta charset="utf-8" />
<title>dd() - Dump & Die</title>
<style>
  body { margin: 0; padding: 24px; background: #151521; color: #e4e4e7; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; }
  .header { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 16px; }
  .title-wrap { display: flex; align-items: center; gap: 10px; }
  .badge { background: rgba(0, 158, 247, 0.15); color: #009ef7; padding: 3px 8px; border-radius: 6px; font-size: 12px; font-weight: 700; }
  h2 { margin: 0; color: #f4f4f5; font-size: 15px; }
  .actions { display: flex; gap: 8px; }
  .btn { background: #2b2b40; color: #e4e4e7; border: 1px solid #3f3f5a; border-radius: 6px; padding: 5px 10px; font-size: 12px; cursor: pointer; }
  .btn:hover { background: #3a3a54; }
  .box { padding: 16px 20px; background: #1e1e2d; border: 1px solid #2b2b40; border-radius: 10px; overflow: auto; line-height: 1.7; font-size: 13px; }
  .leaf { padding-left: 16px; white-space: pre-wrap; }
  .node > summary { list-style: none; cursor: pointer; user-select: none; display: inline-flex; align-items: center; gap: 4px; }
  .node > summary::-webkit-details-marker { display: none; }
  .node > summary::before { content: '▶'; display: inline-block; width: 12px; font-size: 10px; color: #71717a; transition: transform 0.12s ease; }
  .node[open] > summary::before { content: '▼'; color: #009ef7; }
  .node[open] > summary .meta { display: none; }
  .node:not([open]) > summary::after { content: '...'; color: #71717a; margin-left: 2px; }
  .meta { color: #71717a; font-size: 11px; }
  .children { padding-left: 20px; border-left: 1px dashed #2b2b40; margin-left: 5px; }
  .close-line { padding-left: 16px; }
  .key { color: #7dd3fc; font-weight: 600; }
  .str { color: #fcd34d; }
  .num { color: #34d399; }
  .bool { color: #e879f9; font-weight: 600; }
  .punct { color: #94a3b8; }
</style>
</head>
<body>
  <div class="header">
    <div class="title-wrap">
      <span class="badge">dd()</span>
      <h2>Laravel / Inertia-Framework Dump &amp; Die</h2>
    </div>
    <div class="actions">
      <button class="btn" onclick="document.querySelectorAll('details.node').forEach(d => d.open = true)">فتح الكل</button>
      <button class="btn" onclick="document.querySelectorAll('details.node').forEach(d => d.open = false)">طي الكل</button>
    </div>
  </div>
  <div class="box">${treeHtml}</div>
</body>
</html>`);
            win.document.close();
        }
    }

    return payload;
}

export function collect(items = []) {
    return new Collection(items);
}

if (typeof window !== 'undefined') {
    window.dd = dd;
    window.collect = collect;
}
