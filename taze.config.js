import { defineConfig } from 'taze'

export default defineConfig({
  recursive: true,
  ignorePaths: [
    '**/node_modules/**',
    '**/test/**',
    'web/core/**',
    'web/modules/contrib/**',
    'web/themes/contrib/**',
    'recipes/**',
    'web/libraries/**',
    '.ddev/**',
  ],
})
