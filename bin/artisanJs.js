#!/usr/bin/env node

import fs from 'node:fs';
import path from 'node:path';

const [, , command, rawTarget] = process.argv;

const BASE_DIRS = {
    controller: path.resolve(process.cwd(), 'resources/js/pages/App/Controllers'),
    request: path.resolve(process.cwd(), 'resources/js/pages/App/Requests'),
    model: path.resolve(process.cwd(), 'resources/js/pages/App/Models'),
    page: path.resolve(process.cwd(), 'resources/js/pages'),
};

function printUsage() {
    console.log(`
Inertia-Framework CLI (artisanJs)

Usage:
  node artisanJs make:controller <NameController>
  node artisanJs make:request <NameRequest>
  node artisanJs make:model <ModelName>
  node artisanJs make:page <PageName>
  node artisanJs delete:controller <NameController>
  node artisanJs delete:request <NameRequest>
  node artisanJs delete:model <ModelName>
  node artisanJs delete:page <PageName>
`);
}

function normalizeName(target, suffix) {
    const clean = target.replace(/\\/g, '/').replace(/^\/+|\/+$/g, '');
    if (suffix && !clean.endsWith(suffix)) {
        return `${clean}${suffix}`;
    }
    return clean;
}

function controllerTemplate(className) {
    return `import { Controller } from 'inertia-framework';

export default class ${className} extends Controller {
    index(target) {
        return this.get(target);
    }

    store(target, data, options = {}) {
        return this.post(target, data, options);
    }
}
`;
}

function requestTemplate(className) {
    return `import { Request } from 'inertia-framework';

export default class ${className} extends Request {
    defaults() {
        return {};
    }

    rules() {
        return {};
    }

    messages() {
        return {};
    }
}
`;
}

function pageTemplate(componentName) {
    return `import { Head } from '@inertiajs/react';

export default function ${componentName}() {
    return (
        <>
            <Head title="${componentName}" />
            <div className="p-6">
                <h1 className="text-xl font-semibold">${componentName}</h1>
            </div>
        </>
    );
}
`;
}

function modelTemplate(modelName) {
    return `export const ${modelName.toUpperCase()}_DATA = [];\n`;
}

function toPascalCase(str) {
    return str
        .split(/[-_]/g)
        .filter(Boolean)
        .map((part) => part.charAt(0).toUpperCase() + part.slice(1))
        .join('');
}

function makeFile(type, target) {
    const suffix =
        type === 'controller'
            ? 'Controller'
            : type === 'request'
              ? 'Request'
              : '';
    const normalized = normalizeName(target, suffix);
    const ext = type === 'page' ? '.jsx' : '.js';
    const filePath = path.join(BASE_DIRS[type], `${normalized}${ext}`);

    if (fs.existsSync(filePath)) {
        console.error(`Error: ${filePath} already exists.`);
        process.exit(1);
    }

    fs.mkdirSync(path.dirname(filePath), { recursive: true });

    const baseName = path.basename(normalized);
    const className = toPascalCase(baseName);

    const content =
        type === 'controller'
            ? controllerTemplate(className)
            : type === 'request'
              ? requestTemplate(className)
              : type === 'model'
                ? modelTemplate(className)
                : pageTemplate(className);

    fs.writeFileSync(filePath, content, 'utf8');
    console.log(`Created ${type}: ${path.relative(process.cwd(), filePath)}`);
}

function deleteFile(type, target) {
    const suffix =
        type === 'controller'
            ? 'Controller'
            : type === 'request'
              ? 'Request'
              : '';
    const normalized = normalizeName(target, suffix);
    const ext = type === 'page' ? '.jsx' : '.js';
    const filePath = path.join(BASE_DIRS[type], `${normalized}${ext}`);

    if (!fs.existsSync(filePath)) {
        console.error(`Error: ${filePath} does not exist.`);
        process.exit(1);
    }

    fs.unlinkSync(filePath);
    console.log(`Deleted ${type}: ${path.relative(process.cwd(), filePath)}`);
}

if (!command || !rawTarget) {
    printUsage();
    process.exit(1);
}

const [action, type] = command.split(':');
if (
    !['make', 'delete'].includes(action) ||
    !['controller', 'request', 'model', 'page'].includes(type)
) {
    printUsage();
    process.exit(1);
}

if (action === 'make') {
    makeFile(type, rawTarget);
} else {
    deleteFile(type, rawTarget);
}
