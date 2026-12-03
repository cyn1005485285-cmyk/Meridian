import { shallowRef } from 'vue';
import type { NoticeType } from '@/components/ui/Notice.vue';

/** 确认弹窗（原型里的 RESET PASSWORD、DISABLE、DELETE ROLE 等居中弹窗） */
export interface ConfirmOptions {
    eyebrow?: string;
    title: string;
    sub?: string;
    /** 弹窗正文，显示成一条提示条 */
    message: string;
    noticeType?: NoticeType;
    okText?: string;
    /** 危险操作（停用、删除）用红色按钮 */
    danger?: boolean;
    /** null 表示只有一个按钮（如「知道了」） */
    cancelText?: string | null;
}

export const confirmState = shallowRef<(ConfirmOptions & { resolve: (ok: boolean) => void }) | null>(null);

export function confirmDialog(options: ConfirmOptions): Promise<boolean> {
    confirmState.value?.resolve(false);
    return new Promise((resolve) => {
        confirmState.value = { ...options, resolve };
    });
}

export function closeConfirm(ok: boolean) {
    const current = confirmState.value;
    confirmState.value = null;
    current?.resolve(ok);
}
