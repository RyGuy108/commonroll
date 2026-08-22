import type { PropsWithChildren } from 'react';
import { createContext, useCallback, useContext, useEffect, useMemo, useState } from 'react';

import {
  createHouseholdInvitation,
  createMemberServiceRequest,
  loadMemberSnapshot,
  respondToHouseholdInvitation,
  saveMemberPreferences,
} from './member-api';
import { useMemberAuth } from './member-auth';
import { memberPreview } from './member-preview';
import type {
  HouseholdInvitationInput,
  MemberPreferences,
  MemberSnapshot,
  ServiceRequestInput,
} from './member-types';

type MemberDataContextValue = {
  snapshot: MemberSnapshot;
  source: 'live' | 'preview';
  loading: boolean;
  saving: boolean;
  error: string;
  refresh: () => Promise<void>;
  inviteHouseholdMember: (input: HouseholdInvitationInput) => Promise<boolean>;
  respondToHousehold: (id: string, decision: 'accept' | 'decline' | 'cancel') => Promise<boolean>;
  savePreferences: (preferences: MemberPreferences) => Promise<boolean>;
  submitServiceRequest: (input: ServiceRequestInput) => Promise<boolean>;
};

const MemberDataContext = createContext<MemberDataContextValue | null>(null);

export function MemberDataProvider({ children }: PropsWithChildren) {
  const auth = useMemberAuth();
  const [snapshot, setSnapshot] = useState(memberPreview);
  const [source, setSource] = useState<'live' | 'preview'>('preview');
  const [loading, setLoading] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  const refresh = useCallback(async () => {
    if (auth.status !== 'signed_in' || !auth.accessToken) {
      setSnapshot(memberPreview);
      setSource('preview');
      setError('');
      return;
    }
    setLoading(true);
    setError('');
    try {
      setSnapshot(await loadMemberSnapshot(auth.accessToken));
      setSource('live');
    } catch (requestError) {
      setSnapshot(memberPreview);
      setSource('preview');
      setError(requestError instanceof Error ? requestError.message : 'Member information is unavailable.');
    } finally {
      setLoading(false);
    }
  }, [auth.accessToken, auth.status]);

  useEffect(() => {
    let active = true;
    const controller = new AbortController();
    if (auth.status === 'signed_in' && auth.accessToken) {
      void loadMemberSnapshot(auth.accessToken, controller.signal)
        .then((nextSnapshot) => {
          if (active) {
            setSnapshot(nextSnapshot);
            setSource('live');
            setError('');
          }
        })
        .catch((requestError: unknown) => {
          if (active && !controller.signal.aborted) {
            setSnapshot(memberPreview);
            setSource('preview');
            setError(requestError instanceof Error ? requestError.message : 'Member information is unavailable.');
          }
        })
        .finally(() => {
          if (active) setLoading(false);
        });
    } else {
      void Promise.resolve().then(() => {
        if (active) {
          setSnapshot(memberPreview);
          setSource('preview');
          setError('');
          setLoading(false);
        }
      });
    }
    return () => {
      active = false;
      controller.abort();
    };
  }, [auth.accessToken, auth.status]);

  const mutate = useCallback(
    async (operation: (accessToken: string) => Promise<MemberSnapshot>): Promise<boolean> => {
      if (auth.status !== 'signed_in' || !auth.accessToken) {
        setError('Sign in securely before changing member information.');
        return false;
      }
      setSaving(true);
      setError('');
      try {
        setSnapshot(await operation(auth.accessToken));
        setSource('live');
        return true;
      } catch (requestError) {
        setError(requestError instanceof Error ? requestError.message : 'The member request failed.');
        return false;
      } finally {
        setSaving(false);
      }
    },
    [auth.accessToken, auth.status],
  );

  const value = useMemo<MemberDataContextValue>(
    () => ({
      snapshot,
      source,
      loading,
      saving,
      error,
      refresh,
      inviteHouseholdMember: (input) =>
        mutate((accessToken) => createHouseholdInvitation(accessToken, input)),
      respondToHousehold: (id, decision) =>
        mutate((accessToken) => respondToHouseholdInvitation(accessToken, id, decision)),
      savePreferences: (preferences) =>
        mutate((accessToken) => saveMemberPreferences(accessToken, preferences)),
      submitServiceRequest: (input) =>
        mutate((accessToken) => createMemberServiceRequest(accessToken, input)),
    }),
    [error, loading, mutate, refresh, saving, snapshot, source],
  );

  return <MemberDataContext.Provider value={value}>{children}</MemberDataContext.Provider>;
}

export function useMemberData(): MemberDataContextValue {
  const context = useContext(MemberDataContext);
  if (!context) {
    throw new Error('useMemberData must be used inside MemberDataProvider.');
  }
  return context;
}
