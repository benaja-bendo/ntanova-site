import { fileURLToPath, URL } from 'node:url';
import { defineConfig } from 'vitest/config';

export default defineConfig({
  resolve: { alias: { '@': fileURLToPath(new URL('./src', import.meta.url)) } },
  define: { __VERSION_APP__: JSON.stringify('test') },
  test: {
    include: ['tests/unitaires/**/*.test.{ts,tsx}'],
    environment: 'node',
    setupFiles: ['tests/unitaires/installation.ts'],
  },
});
