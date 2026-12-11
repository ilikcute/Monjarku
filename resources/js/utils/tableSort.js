const collator = new Intl.Collator('id', { numeric: true, sensitivity: 'base' });

const EMPTY_SENTINELS = new Set(['', '-', '—', 'n/a', 'belum pernah', 'tanpa batas']);

const IPV4_REGEX = /^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/;

// Matches formatted rates & sizes like "1.25 Mbps", "500 Kbps", "12.4 MB", "950 B", "3.1 GB"
const SIZE_OR_RATE_REGEX = /^([+-]?\d+(?:[.,]\d+)?)\s*(bps|kbps|mbps|gbps|tbps|b|kb|mb|gb|tb)$/i;

// Matches display timestamps used across NetWatch:
// "08:41, 11 Dec 2026", "08:41:20, 11 Dec 2026", "08:41, 11 Dec"
const DISPLAY_DATE_REGEX = /^(\d{1,2}):(\d{2})(?::(\d{2}))?,\s*(\d{1,2})\s+([A-Za-z]{3,})(?:\s+(\d{4}))?$/;

const MONTH_INDEX = {
    jan: 0,
    feb: 1,
    mar: 2,
    apr: 3,
    may: 4,
    mei: 4,
    jun: 5,
    jul: 6,
    aug: 7,
    agu: 7,
    sep: 8,
    oct: 9,
    okt: 9,
    nov: 10,
    dec: 11,
    des: 11,
};

const UNIT_MULTIPLIERS = {
    b: 1,
    kb: 1024,
    mb: 1024 ** 2,
    gb: 1024 ** 3,
    tb: 1024 ** 4,
    bps: 1,
    kbps: 1000,
    mbps: 1000 ** 2,
    gbps: 1000 ** 3,
    tbps: 1000 ** 4,
};

/**
 * Safely read a dot-notated path (e.g. "router.name") from an object.
 */
export function getNestedValue(row, path) {
    if (!row || !path) return undefined;
    if (Object.prototype.hasOwnProperty.call(row, path)) {
        return row[path];
    }

    return String(path)
        .split('.')
        .reduce((acc, part) => (acc != null ? acc[part] : undefined), row);
}

/**
 * Check whether a cell value should be treated as empty (always sorted last).
 */
export function isEmptyValue(value) {
    if (value === null || value === undefined) return true;
    if (typeof value === 'number') return Number.isNaN(value);
    if (typeof value === 'string') {
        return EMPTY_SENTINELS.has(value.trim().toLowerCase());
    }
    return false;
}

/**
 * Convert an IPv4 string to an unsigned 32-bit integer for accurate numeric sorting.
 */
export function parseIpv4(value) {
    if (typeof value !== 'string') return null;
    const match = value.trim().match(IPV4_REGEX);
    if (!match) return null;

    let result = 0;
    for (let i = 1; i <= 4; i++) {
        const octet = Number(match[i]);
        if (octet > 255) return null;
        result = result * 256 + octet;
    }

    return result;
}

/**
 * Convert formatted byte/rate strings ("1.5 Mbps", "320 KB") to base numeric units.
 */
export function parseSizeOrRate(value) {
    if (typeof value === 'number') return value;
    if (typeof value !== 'string') return null;

    const match = value.trim().match(SIZE_OR_RATE_REGEX);
    if (!match) return null;

    const amount = Number(match[1].replace(',', '.'));
    const unit = match[2].toLowerCase();
    if (Number.isNaN(amount) || !(unit in UNIT_MULTIPLIERS)) return null;

    return amount * UNIT_MULTIPLIERS[unit];
}

/**
 * Convert NetWatch Indonesian duration strings ("45 dtk", "12 mnt", "2 jam 5 mnt") to seconds.
 */
export function parseDuration(value) {
    if (typeof value === 'number') return value;
    if (typeof value !== 'string') return null;

    const trimmed = value.trim().toLowerCase();
    const match = trimmed.match(/^(?:(\d+)\s*jam)?\s*(?:(\d+)\s*mnt)?\s*(?:(\d+)\s*dtk)?$/);
    if (!match || (!match[1] && !match[2] && !match[3])) return null;

    const hours = Number(match[1] || 0);
    const minutes = Number(match[2] || 0);
    const seconds = Number(match[3] || 0);

    return hours * 3600 + minutes * 60 + seconds;
}

/**
 * Convert NetWatch display timestamps or ISO date strings to epoch milliseconds.
 */
export function parseDisplayDate(value) {
    if (value instanceof Date) {
        const ts = value.getTime();
        return Number.isNaN(ts) ? null : ts;
    }
    if (typeof value === 'number') return value;
    if (typeof value !== 'string') return null;

    const trimmed = value.trim();
    const displayMatch = trimmed.match(DISPLAY_DATE_REGEX);
    if (displayMatch) {
        const hour = Number(displayMatch[1]);
        const minute = Number(displayMatch[2]);
        const second = Number(displayMatch[3] || 0);
        const day = Number(displayMatch[4]);
        const monthKey = displayMatch[5].slice(0, 3).toLowerCase();
        const year = displayMatch[6] ? Number(displayMatch[6]) : new Date().getFullYear();

        if (monthKey in MONTH_INDEX) {
            return Date.UTC(year, MONTH_INDEX[monthKey], day, hour, minute, second);
        }
    }

    // Standard ISO / RFC date strings (require date-like separator to avoid treating plain numbers as dates)
    if (/^\d{4}-\d{2}-\d{2}/.test(trimmed)) {
        const ts = Date.parse(trimmed);
        return Number.isNaN(ts) ? null : ts;
    }

    return null;
}

/**
 * Parse plain numeric strings including optional trailing "%", "x", "ms", "Mbps", etc.
 */
function parseNumeric(value) {
    if (typeof value === 'number') {
        return Number.isNaN(value) ? null : value;
    }
    if (typeof value !== 'string') return null;

    const cleaned = value.trim().replace(/(%|x|ms)$/i, '').trim();
    if (!/^[+-]?\d+(?:\.\d+)?$/.test(cleaned)) return null;

    const num = Number(cleaned);
    return Number.isNaN(num) ? null : num;
}

/**
 * Compare two values according to the requested type (or automatic smart detection).
 */
export function compareTableValues(a, b, type = 'auto') {
    const aEmpty = isEmptyValue(a);
    const bEmpty = isEmptyValue(b);

    if (aEmpty && bEmpty) return 0;
    if (aEmpty) return 1;
    if (bEmpty) return -1;

    if (type === 'boolean' || (type === 'auto' && typeof a === 'boolean' && typeof b === 'boolean')) {
        return Number(Boolean(a)) - Number(Boolean(b));
    }

    if (type === 'number') {
        const na = parseNumeric(a);
        const nb = parseNumeric(b);
        if (na !== null && nb !== null) return na - nb;
    }

    if (type === 'ip') {
        const ia = parseIpv4(String(a));
        const ib = parseIpv4(String(b));
        if (ia !== null && ib !== null) return ia - ib;
    }

    if (type === 'bytes') {
        const ba = parseSizeOrRate(a);
        const bb = parseSizeOrRate(b);
        if (ba !== null && bb !== null) return ba - bb;
    }

    if (type === 'duration') {
        const da = parseDuration(a);
        const db = parseDuration(b);
        if (da !== null && db !== null) return da - db;
    }

    if (type === 'date') {
        const ta = parseDisplayDate(a);
        const tb = parseDisplayDate(b);
        if (ta !== null && tb !== null) return ta - tb;
    }

    if (type === 'auto') {
        // 1. Direct numbers or numeric strings ("85%", "12x", "14 ms")
        const na = parseNumeric(a);
        const nb = parseNumeric(b);
        if (na !== null && nb !== null) return na - nb;

        // 2. IPv4 addresses ("192.168.25.2" < "192.168.25.10")
        const ia = parseIpv4(String(a));
        const ib = parseIpv4(String(b));
        if (ia !== null && ib !== null) return ia - ib;

        // 3. Formatted bytes / bandwidth rates ("500 Kbps" < "1.2 Mbps")
        const ba = parseSizeOrRate(a);
        const bb = parseSizeOrRate(b);
        if (ba !== null && bb !== null) return ba - bb;

        // 4. Display or ISO timestamps ("08:41, 11 Dec 2026")
        const ta = parseDisplayDate(a);
        const tb = parseDisplayDate(b);
        if (ta !== null && tb !== null) return ta - tb;

        // 5. Durations ("45 dtk" < "2 mnt")
        const da = parseDuration(a);
        const db = parseDuration(b);
        if (da !== null && db !== null) return da - db;
    }

    return collator.compare(String(a), String(b));
}

/**
 * Pure helper to return a new sorted copy of table rows without mutating input.
 * Empty values are always kept at the bottom regardless of asc/desc direction.
 *
 * @param {Array} rows
 * @param {{ key?: string | null, direction?: 'asc' | 'desc', getter?: (row: any) => any, type?: string }} options
 * @returns {Array}
 */
export function sortTableRows(rows, { key = null, direction = 'asc', getter = null, type = 'auto' } = {}) {
    if (!Array.isArray(rows) || rows.length <= 1 || (!key && !getter)) {
        return Array.isArray(rows) ? [...rows] : [];
    }

    const factor = direction === 'desc' ? -1 : 1;

    // Preserve stability via original index tie-breaker
    return rows
        .map((row, index) => ({
            row,
            index,
            value: getter ? getter(row) : getNestedValue(row, key),
        }))
        .sort((a, b) => {
            const aEmpty = isEmptyValue(a.value);
            const bEmpty = isEmptyValue(b.value);

            // Always keep empty values at the bottom in both asc and desc modes
            if (aEmpty && bEmpty) return a.index - b.index;
            if (aEmpty) return 1;
            if (bEmpty) return -1;

            const cmp = compareTableValues(a.value, b.value, type);
            if (cmp !== 0) {
                return cmp * factor;
            }
            return a.index - b.index;
        })
        .map((entry) => entry.row);
}
