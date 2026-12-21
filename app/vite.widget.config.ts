import { defineConfig } from 'vite';
export default defineConfig({
  publicDir: false,
  plugins: [
    {
      name: 'legacy-widget-entry',
      generateBundle(_options, bundle) {
        const entry = bundle['assistant.js'];
        if (entry?.type === 'chunk')
          this.emitFile({ type: 'asset', fileName: 'chatbot.js', source: entry.code });
      },
    },
  ],
  build: {
    outDir: 'public/widget/v1',
    emptyOutDir: true,
    lib: {
      entry: 'resources/widget/assistant.ts',
      name: 'iTechOrbitWidget',
      formats: ['iife'],
      fileName: () => 'assistant.js',
    },
  },
});
