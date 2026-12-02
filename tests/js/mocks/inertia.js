import { vi } from 'vitest';
import { isReactive, ref } from 'vue';

// The Inertia router of the control panel (`@inertiajs/vue3`, from the control panel's import map)
export const router = {
  visit: vi.fn(),
  post: vi.fn(),
  on: vi.fn(() => () => {}),
};

// The state remembered in the history entry: the initial state (a new entry). Like Inertia, a plain object gives a ref
export const useRemember = vi.fn(data => (isReactive(data) ? data : ref(data)));
