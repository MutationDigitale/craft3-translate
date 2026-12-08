import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';

// The control panel build: an entry loaded on every page of the Craft 6 control panel (see `Translate::$vite`), registering
// the plugin's Inertia pages. Vue, Inertia and Craft's `@craftcms/cp` module are the control panel's own (its import map).
export default defineConfig({
  plugins: [
    vue({
      template: {
        compilerOptions: {
          // The web components of the Craft 6 control panel (e.g. `craft-button`)
          isCustomElement: tag => tag.startsWith('craft-'),
        },
      },
    }),
  ],
  base: './',
  publicDir: false,
  build: {
    outDir: 'public/build',
    emptyOutDir: true,
    manifest: 'manifest.json',
    // Like Craft's builds: no source maps in the committed build
    sourcemap: false,
    target: 'es2022',
    rollupOptions: {
      input: ['assets/cp.js'],
      external: ['vue', '@craftcms/cp', '@inertiajs/vue3'],
      output: {
        entryFileNames: 'assets/[name]-[hash].js',
        chunkFileNames: 'assets/[name]-[hash].js',
        assetFileNames: 'assets/[name]-[hash][extname]',
      },
    },
  },
});
