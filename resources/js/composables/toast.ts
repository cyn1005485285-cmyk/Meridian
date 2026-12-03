import { reactive } from 'vue';

/** 右下角提示（规划包 toast）：2.6 秒后自动消失 */
export interface ToastItem {
    id: number;
    message: string;
    type: '' | 'error' | 'warn';
    out: boolean;
}

export const toasts = reactive<ToastItem[]>([]);
let seq = 0;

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
