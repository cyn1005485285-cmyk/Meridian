/** 前端入口：创建 Vue 应用，挂上 Pinia（登录状态）和路由，加载规划包样式，挂到 app.blade.php 里的 #app。 */
import { createApp } from 'vue';
import { createPinia } from 'pinia';
import '../css/app.css';
import App from './App.vue';
import router from './router';

const app = createApp(App);
app.use(createPinia());
app.use(router);
app.mount('#app');
