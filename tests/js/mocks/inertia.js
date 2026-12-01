import { vi } from 'vitest';

// The Inertia router of the control panel (`@inertiajs/vue3`, from the control panel's import map)
export const router = {
  visit: vi.fn(),
  post: vi.fn(),
  on: vi.fn(() => () => {}),
};
