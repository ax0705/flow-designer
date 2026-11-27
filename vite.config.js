import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import { resolve } from 'node:path';

// Builds dist/flow-designer.js (IIFE, global FlowDesigner — React and xyflow are inside) and dist/flow-designer.css.
export default defineConfig({
    plugins: [react()],
    publicDir: false,
    define: { 'process.env.NODE_ENV': JSON.stringify('production') },
    build: {
        outDir: resolve(__dirname, 'dist'),
        emptyOutDir: true,
        cssCodeSplit: false,
        sourcemap: false,
        lib: {
            entry: resolve(__dirname, 'resources/js/src/index.tsx'),
            name: 'FlowDesigner',
            formats: ['iife'],
            fileName: () => 'flow-designer.js',
            cssFileName: 'flow-designer',
        },
        rollupOptions: { output: { inlineDynamicImports: true } },
    },
});
