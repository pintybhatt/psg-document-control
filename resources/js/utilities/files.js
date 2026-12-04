/**
 * Format a byte count into a compact human-readable file size label.
 *
 * @param {number|string|null|undefined} bytes
 * @returns {string}
 */
export function formatFileSize(bytes) {
    if (bytes === null || bytes === undefined || bytes === '') {
        return '';
    }
    const value = Number(bytes);
    if (!Number.isFinite(value) || value < 0) {
        return '';
    }
    if (value < 1024) {
        return `${Math.round(value)} B`;
    }
    if (value < 1024 * 1024) {
        return `${Math.max(1, Math.ceil(value / 1024))} KB`;
    }
    return `${(value / (1024 * 1024)).toFixed(2)} MB`;
}
