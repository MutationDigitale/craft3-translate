import js from '@eslint/js';
import pluginVue from 'eslint-plugin-vue';

export default [
  {
    ignores: ['public/build/**', 'node_modules/**', 'vendor/**'],
  },
  js.configs.recommended,
  ...pluginVue.configs['flat/essential'],
  {
    rules: {
      'semi': [2, 'always'],
      'no-console': process.env.NODE_ENV === 'production' ? 'error' : 'off',
      'no-debugger': process.env.NODE_ENV === 'production' ? 'error' : 'off',
      'no-undef': 'off',
      // The `slot` attributes are the slots of the web components of the Craft 6 control panel (e.g. `<input slot="input">` in
      // a `craft-input`), not Vue slots
      'vue/no-deprecated-slot-attribute': 'off',
    },
  },
  {
    // Named like the Inertia pages of Craft (e.g. `utilities/Show.vue`)
    files: ['assets/pages/**/*.vue'],
    rules: {
      'vue/multi-word-component-names': 'off',
    },
  },
];
