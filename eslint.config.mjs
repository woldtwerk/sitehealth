import config from '@ueberbit/eslint-config'

// The shared config only switches TypeScript/React on when `typescript` and
// `react` resolve from the repo root, which they do not with pnpm's strict
// node_modules. Without them .ts/.tsx match no config object and ESLint
// silently skips them, so both are enabled explicitly. Not type-aware (no
// `tsconfigPath`): the tsconfigs form an extends chain through
// sdc_islands_react, see docs/islands-shadcn.md.
export default config({
  typescript: true,
  react: true,
  jsx: { a11y: true },
}, {
  // Plain Node programs (SSR sidecar, build helpers, checks): top-level await,
  // the process/Buffer globals and console output are how they work.
  name: 'sitehealth/node-scripts',
  files: [
    'web/modules/custom/asset_pipeline/node/**',
    'web/modules/custom/*/ssr/**',
    'web/modules/custom/*/modules/*/ssr/**',
    'web/modules/custom/*/build/**',
    'web/modules/custom/*/tests/**/*.mjs',
    'web/modules/custom/*/vite.config.mjs',
    'worker/**',
  ],
  languageOptions: { globals: { Bun: 'readonly' } },
  rules: {
    'antfu/no-top-level-await': 'off',
    'node/prefer-global/buffer': 'off',
    'node/prefer-global/process': 'off',
    'no-console': 'off',
  },
}, {
  // Islands are server-rendered and hydrated, there is no Fast Refresh, and
  // shadcn primitives export a component next to its variants helper.
  name: 'sitehealth/no-fast-refresh',
  files: ['**/*.tsx'],
  rules: { 'react-refresh/only-export-components': 'off' },
})
