import { previewFeed } from './preview-feed';
import type { OperationsFeedResult, PublicRecord, SiteFeed } from './types';

const LOCAL_OPERATIONS_URL = 'http://iskcon-round-rock-crm.ddev.site:8085';
const OFFICIAL_WEBSITE_URL = 'https://www.roundrockiskcon.com';
const LOCAL_JOIN_URL = 'http://iskcon-round-rock-crm.ddev.site:8081/join';

export const operationsBaseUrl = trimTrailingSlash(
  process.env.EXPO_PUBLIC_OPERATIONS_URL || LOCAL_OPERATIONS_URL,
);
export const websiteUrl = trimTrailingSlash(
  process.env.EXPO_PUBLIC_WEBSITE_URL || OFFICIAL_WEBSITE_URL,
);
export const joinUrl = process.env.EXPO_PUBLIC_JOIN_URL || LOCAL_JOIN_URL;
export const memberAuthUrl = process.env.EXPO_PUBLIC_MEMBER_AUTH_URL?.trim() || '';

function trimTrailingSlash(value: string): string {
  return value.trim().replace(/\/+$/, '');
}

function isPublicRecord(value: unknown): value is PublicRecord {
  if (!value || typeof value !== 'object') {
    return false;
  }
  const record = value as Partial<PublicRecord>;
  return (
    typeof record.id === 'string' &&
    typeof record.kind === 'string' &&
    typeof record.updatedAt === 'string' &&
    !!record.data &&
    typeof record.data === 'object' &&
    typeof record.data.title === 'string'
  );
}

function parseSiteFeed(value: unknown): SiteFeed {
  if (!value || typeof value !== 'object') {
    throw new Error('The Temple Operations response was not an object.');
  }
  const feed = value as Partial<SiteFeed>;
  const recordCollections = [
    feed.offerings,
    feed.sevaOpportunities,
    feed.campaigns,
    feed.updates,
  ];
  if (
    feed.schemaVersion !== 1 ||
    typeof feed.generatedAt !== 'string' ||
    !recordCollections.every(
      (collection) => Array.isArray(collection) && collection.every(isPublicRecord),
    ) ||
    !Array.isArray(feed.donorWall)
  ) {
    throw new Error('The Temple Operations response did not match schema version 1.');
  }
  return feed as SiteFeed;
}

export async function loadOperationsFeed(signal?: AbortSignal): Promise<OperationsFeedResult> {
  try {
    const response = await fetch(`${operationsBaseUrl}/api/v1/site-feed`, {
      headers: { Accept: 'application/json' },
      signal,
    });
    if (!response.ok) {
      throw new Error(`Temple Operations returned ${response.status}.`);
    }
    return { feed: parseSiteFeed(await response.json()), source: 'live' };
  } catch (error) {
    if (error instanceof Error && error.name === 'AbortError') {
      throw error;
    }
    return {
      feed: previewFeed,
      source: 'preview',
      message: 'Live temple information is unavailable. Showing clearly marked preview content.',
    };
  }
}

export function registrationUrl(recordId: string): string {
  return `${operationsBaseUrl}/register?offering=${encodeURIComponent(recordId)}`;
}

export function volunteerUrl(recordId: string): string {
  return `${operationsBaseUrl}/volunteer?shift=${encodeURIComponent(recordId)}`;
}

export function pledgeUrl(recordId: string): string {
  return `${operationsBaseUrl}/pledge?campaign=${encodeURIComponent(recordId)}`;
}
