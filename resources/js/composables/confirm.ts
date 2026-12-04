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

/** 当前打开的确认弹窗（同一时间只有一个）及其结果回调。 */
export const confirmState = shallowRef<(ConfirmOptions & { resolve: (ok: boolean) => void }) | null>(null);

/** 打开确认弹窗，用户点确定返回 true，点取消、关闭或按 Esc 返回 false。已有一个打开时，旧的按取消处理。 */
export function confirmDialog(options: ConfirmOptions): Promise<boolean> {
    confirmState.value?.resolve(false);
    return new Promise((resolve) => {
        confirmState.value = { ...options, resolve };
    });
}

/** 关闭确认弹窗并把结果交给等待的调用方。 */
export function closeConfirm(ok: boolean) {
    const current = confirmState.value;
    confirmState.value = null;
    current?.resolve(ok);
}
