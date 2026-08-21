import type { PublicRecord } from './types';

export function recordLabel(record: PublicRecord): string {
  const labels: Record<PublicRecord['kind'], string> = {
    event: 'Temple event',
    program: 'Program',
    volunteer_shift: 'Seva opportunity',
    fundraising_campaign: 'Temple support',
    site_content: record.data.contentType || 'Announcement',
  };
  return labels[record.kind];
}

export function recordSchedule(record: PublicRecord): string | undefined {
  if (record.data.startAt) {
    const date = new Date(record.data.startAt);
    if (!Number.isNaN(date.getTime())) {
      return new Intl.DateTimeFormat(undefined, {
        weekday: 'short',
        month: 'short',
        day: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
      }).format(date);
    }
  }
  return record.data.schedule || record.data.recurrence;
}

export function money(value?: number, currency = 'USD'): string | undefined {
  if (!value || value <= 0) {
    return undefined;
  }
  return new Intl.NumberFormat(undefined, {
    style: 'currency',
    currency,
    maximumFractionDigits: 0,
  }).format(value);
}
