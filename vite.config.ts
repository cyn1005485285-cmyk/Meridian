import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';
import { fileURLToPath, URL } from 'node:url';

/**
 * 前端构建配置（Vite）。npm run dev 热更新开发，npm run build 打包到 public/build（发布包里带，Windows 上不需要 Node）。
 */
export default defineConfig({
    plugins: [
        // 入口文件；Laravel 页面通过 @vite 引用打包结果
        laravel({
            input: ['resources/js/main.ts'],
            refresh: true,
        }),
        // 模板里的图片路径原样保留，不让 Vite 当成模块处理
        vue({
            template: { transformAssetUrls: { base: null, includeAbsolute: false } },
        }),
    ],
    // 「@/」指向 resources/js
    resolve: {
        alias: { '@': fileURLToPath(new URL('./resources/js', import.meta.url)) },
    },
    // 主包较大时不报警告的阈值（KB）
    build: {
        chunkSizeWarningLimit: 1500,
    },
    // 开发时不监听 Laravel 编译的模板缓存，避免反复刷新
    server: {
        watch: { ignored: ['**/storage/framework/views/**'] },
    },
});
