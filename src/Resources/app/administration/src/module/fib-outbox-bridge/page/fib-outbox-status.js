/** The delivery states, in the order an operator cares about them, with the label colour of each. */
export const STATUSES = ['pending', 'processing', 'failed', 'dead', 'published'];

const VARIANTS = {
    pending: 'info',
    processing: 'warning',
    failed: 'warning',
    dead: 'danger',
    published: 'success',
};

export function statusVariant(status) {
    return VARIANTS[status] ?? 'neutral';
}

export function isDue(status) {
    return status === 'pending' || status === 'failed';
}

export function formatDateTime(value) {
    if (!value) {
        return '—';
    }

    return Shopware.Utils.format.date(value, {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}
