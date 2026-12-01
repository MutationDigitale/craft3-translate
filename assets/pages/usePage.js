import { provide } from 'vue';
import mitt from 'mitt';
import { GLOBALS_KEY } from '../helpers';

// The globals of the plugin's pages (see useCraft()): the events emitter shared by the components of the page
export function providePageGlobals () {
  provide(GLOBALS_KEY, { emitter: mitt() });
}
