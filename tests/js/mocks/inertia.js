import { vi } from 'vitest';

// The Inertia router of the control panel (`@inertiajs/vue3`, from the control panel's import map)
export const router = {
  visit: vi.fn(),
  post: vi.fn(),
  on: vi.fn(() => () => {}),
};

// The state remembered in the history entry: the initial state (a new entry). The pages remember a reactive object (Inertia
// gives a ref for a plain one)
export const useRemember = vi.fn(data => data);
