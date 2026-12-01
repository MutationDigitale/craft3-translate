import { defineConfig } from 'vitest/config';
import vue from '@vitejs/plugin-vue';
import { fileURLToPath } from 'node:url';

export default defineConfig({
  plugins: [vue({ template: { compilerOptions: { isCustomElement: tag => tag.startsWith('craft-') } } })],
  resolve: {
    alias: {
      // From the control panel's import map in Craft
      '@inertiajs/vue3': fileURLToPath(new URL('./tests/js/mocks/inertia.js', import.meta.url)),
      '@craftcms/cp': fileURLToPath(new URL('./tests/js/mocks/craft-cp.js', import.meta.url)),
    },
  },
  test: {
    environment: 'jsdom',
    include: ['tests/js/**/*.test.js'],
    setupFiles: ['tests/js/setup.js'],
  },
});
