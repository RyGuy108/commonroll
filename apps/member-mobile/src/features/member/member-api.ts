import type {
  HouseholdInvitationInput,
  MemberPreferences,
  MemberSnapshot,
  ServiceRequestInput,
} from './member-types';

const LOCAL_MEMBER_API =
  'http://iskcon-round-rock-crm.ddev.site/plugins/iskcon-temple-operations/api/member/v1';

export const memberApiBaseUrl = trimTrailingSlash(
  process.env.EXPO_PUBLIC_MEMBER_API_URL || LOCAL_MEMBER_API,
);
export const memberOidcIssuer = trimTrailingSlash(
  process.env.EXPO_PUBLIC_MEMBER_OIDC_ISSUER || '',
);
export const memberOidcClientId = process.env.EXPO_PUBLIC_MEMBER_OIDC_CLIENT_ID?.trim() || '';
export const memberOidcAudience = process.env.EXPO_PUBLIC_MEMBER_OIDC_AUDIENCE?.trim() || '';
export const memberRedirectUrl = process.env.EXPO_PUBLIC_MEMBER_REDIRECT_URL?.trim() || '';
export const memberIdentityConfigured =
  safeMemberEndpoint(memberOidcIssuer) &&
  safeMemberEndpoint(memberApiBaseUrl) &&
  memberOidcClientId !== '' &&
  memberOidcAudience !== '';

function trimTrailingSlash(value: string): string {
  return value.trim().replace(/\/+$/, '');
}

function safeMemberEndpoint(value: string): boolean {
  try {
    const url = new URL(value);
    if (url.protocol === 'https:') return true;
    return (
      url.protocol === 'http:' &&
      (url.hostname === 'localhost' ||
        url.hostname === '127.0.0.1' ||
        url.hostname.endsWith('.ddev.site'))
    );
  } catch {
    return false;
  }
}

function isObject(value: unknown): value is Record<string, unknown> {
  return !!value && typeof value === 'object' && !Array.isArray(value);
}

function isString(value: unknown): value is string {
  return typeof value === 'string';
}

function isHouseholdItem(value: unknown): boolean {
  return (
    isObject(value) &&
    isString(value.id) &&
    isString(value.name) &&
    isString(value.relationship) &&
    isString(value.status) &&
    isString(value.updatedAt) &&
    (value.note === undefined || isString(value.note))
  );
}

function parseMemberSnapshot(value: unknown): MemberSnapshot {
  if (!isObject(value) || value.schemaVersion !== 1 || !isObject(value.member)) {
    throw new Error('The member response did not match schema version 1.');
  }
  const member = value.member;
  const household = value.household;
  const preferences = value.preferences;
  if (
    typeof member.crmPersonId !== 'number' ||
    !isString(member.name) ||
    !isString(member.email) ||
    !isObject(household) ||
    !Array.isArray(household.approved) ||
    !household.approved.every(isHouseholdItem) ||
    !Array.isArray(household.incoming) ||
    !household.incoming.every(isHouseholdItem) ||
    !Array.isArray(household.outgoing) ||
    !household.outgoing.every(isHouseholdItem) ||
    !Array.isArray(value.classUpdates) ||
    !value.classUpdates.every(
      (item) =>
        isObject(item) &&
        ['id', 'programId', 'programTitle', 'title', 'summary', 'updateType', 'dueOn', 'resourceUrl', 'updatedAt'].every(
          (key) => isString(item[key]),
        ),
    ) ||
    !Array.isArray(value.activity) ||
    !value.activity.every(
      (item) =>
        isObject(item) &&
        isString(item.id) &&
        isString(item.kind) &&
        isString(item.title) &&
        isString(item.status) &&
        isString(item.updatedAt),
    ) ||
    !isObject(preferences) ||
    !['classReminders', 'eventReminders', 'sevaReminders', 'householdUpdates'].every(
      (key) => typeof preferences[key] === 'boolean',
    ) ||
    !Array.isArray(value.serviceRequests) ||
    !value.serviceRequests.every(
      (item) =>
        isObject(item) &&
        isString(item.id) &&
        isString(item.requestType) &&
        isString(item.status) &&
        isString(item.updatedAt),
    )
  ) {
    throw new Error('The member response contained invalid or incomplete data.');
  }
  return value as MemberSnapshot;
}

async function memberRequest(
  path: string,
  accessToken: string,
  options: { method?: 'GET' | 'POST' | 'PUT'; body?: unknown; signal?: AbortSignal } = {},
): Promise<MemberSnapshot> {
  if (!accessToken || accessToken.length > 8192) {
    throw new Error('A valid member sign-in is required.');
  }
  const response = await fetch(`${memberApiBaseUrl}${path}`, {
    method: options.method || 'GET',
    headers: {
      Accept: 'application/json',
      Authorization: `Bearer ${accessToken}`,
      ...(options.body === undefined ? {} : { 'Content-Type': 'application/json' }),
    },
    body: options.body === undefined ? undefined : JSON.stringify(options.body),
    signal: options.signal,
  });
  const payload: unknown = await response.json().catch(() => null);
  if (!response.ok) {
    const message = isObject(payload) && isString(payload.message)
      ? payload.message
      : 'The member request could not be completed.';
    throw new Error(message);
  }
  return parseMemberSnapshot(payload);
}

export function loadMemberSnapshot(accessToken: string, signal?: AbortSignal) {
  return memberRequest('/snapshot', accessToken, { signal });
}

export function createHouseholdInvitation(
  accessToken: string,
  input: HouseholdInvitationInput,
) {
  return memberRequest('/household/invitations', accessToken, { method: 'POST', body: input });
}

export function respondToHouseholdInvitation(
  accessToken: string,
  id: string,
  decision: 'accept' | 'decline' | 'cancel',
) {
  return memberRequest('/household/respond', accessToken, {
    method: 'POST',
    body: { id, decision },
  });
}

export function saveMemberPreferences(accessToken: string, preferences: MemberPreferences) {
  return memberRequest('/preferences', accessToken, { method: 'PUT', body: preferences });
}

export function createMemberServiceRequest(accessToken: string, input: ServiceRequestInput) {
  return memberRequest('/service-requests', accessToken, { method: 'POST', body: input });
}
