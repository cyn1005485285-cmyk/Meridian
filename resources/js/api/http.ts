import axios, { AxiosError } from 'axios';
import { toast } from '@/composables/toast';
import router from '@/router';

/**
 * 接口和页面同域：Laravel Session + CSRF。
 * 页面加载时 Laravel 会写入 XSRF-TOKEN Cookie，axios 自动放进 X-XSRF-TOKEN 请求头。
 */
const http = axios.create({
    baseURL: '/api',
    withCredentials: true,
    withXSRFToken: true,
    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    timeout: 120000,
});

interface ErrorBody {
    message?: string;
    reason?: string;
    errors?: Record<string, string[]>;
}

/** 把接口错误变成一句中文提示 */
export function errorText(e: unknown): string {
    const err = e as AxiosError<ErrorBody>;
    const body = err.response?.data;
    if (body?.errors) {
        const first = Object.values(body.errors)[0];
        if (first?.length) return first[0];
    }
    if (body?.message) return body.message;
    if (err.response?.status === 419) return '页面已过期，请刷新后重试';
    if (!err.response) return '无法连接服务器，请检查网络';
    return `请求失败（${err.response.status}）`;
}

http.interceptors.response.use(
    (r) => r,
    (error: AxiosError<ErrorBody>) => {
        const status = error.response?.status;
        const current = router.currentRoute.value;
        // 首次检查登录状态（/auth/me）由路由守卫处理跳转，它知道用户原本要去的页面
        const isSessionCheck = error.config?.url === '/auth/me';
        if (status === 401 && current.name !== 'login' && !isSessionCheck) {
            router.replace({ name: 'login', query: { redirect: current.fullPath } });
        } else if (status === 403 && error.response?.data?.reason === 'must_change_password') {
            router.replace({ name: 'change-password' });
        } else if (status === 419) {
            toast('页面已过期，请刷新后重试', 'error');
        }
        return Promise.reject(error);
    },
);

export default http;
