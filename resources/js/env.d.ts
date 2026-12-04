/** TypeScript 类型声明：Vite 的环境类型，以及让 TS 认识 .vue 文件。 */
/// <reference types="vite/client" />
declare module '*.vue' {
    import type { DefineComponent } from 'vue';
    const component: DefineComponent<object, object, unknown>;
    export default component;
}
