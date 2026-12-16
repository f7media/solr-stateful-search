import js from '@eslint/js';
import globals from 'globals';

export default [
    js.configs.recommended,
    {
        files: ['src/**/*.js'],
        languageOptions: {
            ecmaVersion: 2022,
            sourceType: 'module',
            globals: globals.browser,
        },
        rules: {
            'no-unused-vars': ['error', { argsIgnorePattern: '^_' }],
            eqeqeq: 'error',
            'no-var': 'error',
            'prefer-const': 'error',
            // No markup from strings: suggestions and swapped regions are built from nodes.
            'no-restricted-properties': ['error',
                { property: 'innerHTML', message: 'Build nodes; never assign markup strings.' },
                { property: 'outerHTML', message: 'Build nodes; never assign markup strings.' },
            ],
            'no-restricted-globals': ['error', 'event'],
        },
    },
    {
        files: ['*.mjs', 'scripts/**/*.mjs', 'bench/**/*.mjs'],
        languageOptions: { ecmaVersion: 2022, sourceType: 'module', globals: globals.node },
    },
    {
        // k6 scripts run in k6's own runtime, not in Node.
        files: ['bench/**/*.k6.js'],
        languageOptions: {
            ecmaVersion: 2022,
            sourceType: 'module',
            globals: { __ENV: 'readonly', __ITER: 'readonly', __VU: 'readonly', open: 'readonly' },
        },
    },
    {
        // Node scripts driving a browser: callbacks passed to page.evaluate() run in the page.
        files: ['a11y/**/*.mjs', 'smoke/**/*.mjs'],
        languageOptions: { ecmaVersion: 2022, sourceType: 'module', globals: { ...globals.node, ...globals.browser } },
    },
];
