import { reactive } from 'vue';

/** 右下角提示（规划包 toast）：2.6 秒后自动消失 */
export interface ToastItem {
    id: number;
    message: string;
    type: '' | 'error' | 'warn';
    out: boolean;
}

/** 当前显示的提示列表（可以同时有几条）。 */
export const toasts = reactive<ToastItem[]>([]);
let seq = 0;

/** 弹出一条提示：type 为空是成功（绿），warn 是提醒（黄），error 是错误（红）；2.6 秒后淡出移除。 */
export function toast(message: string, type: ToastItem['type'] = '') {
    const item: ToastItem = { id: ++seq, message, type, out: false };
    toasts.push(item);
    setTimeout(() => {
        const t = toasts.find((x) => x.id === item.id);
        if (t) t.out = true;
        setTimeout(() => {
            const i = toasts.findIndex((x) => x.id === item.id);
            if (i >= 0) toasts.splice(i, 1);
        }, 220);
    }, 2600);
}
