import { describe, expect, it } from 'vitest';

import {
    formatDate,
    formatDateTime,
    formatLocalDateTime,
    formatShortDateTime,
    periodRange,
    toInputDate,
} from './dates';

describe('periodRange', () => {
    const reference = new Date(2026, 10, 20, 12, 0, 0);

    it('returns the reference day for daily', () => {
        expect(periodRange('daily', reference)).toEqual({
            start: '2026-11-20',
            end: '2026-11-20',
        });
    });

    it('returns monday to sunday for weekly', () => {
        expect(periodRange('weekly', reference)).toEqual({
            start: '2026-11-16',
            end: '2026-11-22',
        });
    });

    it('returns the calendar month for monthly', () => {
        expect(periodRange('monthly', reference)).toEqual({
            start: '2026-11-01',
            end: '2026-11-30',
        });
    });
});

describe('formatDate', () => {
    it('formats an ISO date without timezone drift', () => {
        expect(formatDate('2026-11-20')).toBe('20 Nov 2026');
        expect(formatDate('2026-05-20')).toBe('20 Mei 2026');
        expect(formatDate('2026-10-21')).toBe('21 Okt 2026');
    });
});

describe('formatDateTime', () => {
    it('formats an ISO timestamp as local date and time without shifting', () => {
        expect(formatDateTime('2026-11-20T14:30:00.000000Z')).toBe('20 Nov 2026, 14.30');
    });

    it('formats a database timestamp as local date and time without shifting', () => {
        expect(formatDateTime('2026-05-20 08:05:00')).toBe('20 Mei 2026, 08.05');
    });

    it('formats a date-only value at midnight', () => {
        expect(formatDateTime('2026-11-20')).toBe('20 Nov 2026, 00.00');
    });

    it('returns a dash for empty or unparseable values', () => {
        expect(formatDateTime('')).toBe('-');
        expect(formatDateTime('not a date')).toBe('-');
    });
});

describe('formatShortDateTime', () => {
    it('formats a Z timestamp by wall clock without timezone shifting', () => {
        expect(formatShortDateTime('2026-11-30T10:00:00Z')).toBe('30 Nov, 10.00');
        expect(formatShortDateTime('2026-11-30T23:30:00Z')).toBe('30 Nov, 23.30');
    });

    it('formats a database timestamp without shifting', () => {
        expect(formatShortDateTime('2026-05-20 08:05:00')).toBe('20 Mei, 08.05');
    });

    it('formats a date-only value at midnight', () => {
        expect(formatShortDateTime('2026-11-20')).toBe('20 Nov, 00.00');
    });

    it('returns the raw value for unparseable input', () => {
        expect(formatShortDateTime('not a date')).toBe('not a date');
    });
});

describe('formatLocalDateTime', () => {
    const options: Intl.DateTimeFormatOptions = {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    };

    it('converts an ISO UTC timestamp into browser local time', () => {
        const value = '2026-11-30T10:00:00Z';

        expect(formatLocalDateTime(value)).toBe(
            new Intl.DateTimeFormat('id-ID', options).format(new Date(value))
        );
    });

    it('accepts Date instances', () => {
        const value = new Date('2026-11-30T10:00:00Z');

        expect(formatLocalDateTime(value)).toBe(
            new Intl.DateTimeFormat('id-ID', options).format(value)
        );
    });

    it('returns a dash for null, undefined, empty, and invalid values', () => {
        expect(formatLocalDateTime(null)).toBe('-');
        expect(formatLocalDateTime(undefined)).toBe('-');
        expect(formatLocalDateTime('')).toBe('-');
        expect(formatLocalDateTime('not a date')).toBe('-');
    });
});

describe('toInputDate', () => {
    it('keeps a yyyy-mm-dd date', () => {
        expect(toInputDate('2026-11-30')).toBe('2026-11-30');
    });

    it('extracts the date from a database timestamp', () => {
        expect(toInputDate('2026-11-30 00:00:00')).toBe('2026-11-30');
    });

    it('extracts the date from an ISO timestamp', () => {
        expect(toInputDate('2026-11-30T00:00:00.000000Z')).toBe('2026-11-30');
    });

    it('returns an empty string for null', () => {
        expect(toInputDate(null)).toBe('');
    });

    it('returns an empty string for an unparseable value', () => {
        expect(toInputDate('not a date')).toBe('');
    });
});
