import type { PropsWithChildren } from 'react';
import { createContext, useCallback, useContext, useEffect, useMemo, useState } from 'react';
import { Platform } from 'react-native';
import * as AuthSession from 'expo-auth-session';
import * as SecureStore from 'expo-secure-store';
import * as WebBrowser from 'expo-web-browser';

import {
  memberIdentityConfigured,
  memberOidcAudience,
  memberOidcClientId,
  memberOidcIssuer,
  memberRedirectUrl,
} from './member-api';

WebBrowser.maybeCompleteAuthSession();

const STORAGE_KEY = 'iskcon-member-token-v1';
const scopes = ['openid', 'profile', 'email', 'offline_access', 'temple:member'];

type AuthStatus = 'disabled' | 'loading' | 'signed_out' | 'signing_in' | 'signed_in' | 'error';

type MemberAuthContextValue = {
  configured: boolean;
  status: AuthStatus;
  accessToken: string;
  error: string;
  signIn: () => Promise<void>;
  signOut: () => Promise<void>;
};

const MemberAuthContext = createContext<MemberAuthContextValue | null>(null);

async function readStoredToken(): Promise<AuthSession.TokenResponse | null> {
  try {
    const stored = Platform.OS === 'web'
      ? typeof sessionStorage === 'undefined'
        ? null
        : sessionStorage.getItem(STORAGE_KEY)
      : await SecureStore.getItemAsync(STORAGE_KEY);
    if (!stored) {
      return null;
    }
    const value: unknown = JSON.parse(stored);
    if (!value || typeof value !== 'object' || typeof (value as { accessToken?: unknown }).accessToken !== 'string') {
      return null;
    }
    return new AuthSession.TokenResponse(value as AuthSession.TokenResponseConfig);
  } catch {
    return null;
  }
}

async function storeToken(token: AuthSession.TokenResponse | null): Promise<void> {
  if (Platform.OS === 'web') {
    if (typeof sessionStorage === 'undefined') {
      return;
    }
    if (token === null) {
      sessionStorage.removeItem(STORAGE_KEY);
    } else {
      sessionStorage.setItem(STORAGE_KEY, JSON.stringify(token.getRequestConfig()));
    }
    return;
  }
  if (token === null) {
    await SecureStore.deleteItemAsync(STORAGE_KEY);
  } else {
    await SecureStore.setItemAsync(STORAGE_KEY, JSON.stringify(token.getRequestConfig()), {
      keychainAccessible: SecureStore.WHEN_UNLOCKED_THIS_DEVICE_ONLY,
    });
  }
}

function redirectUri(): string {
  return memberRedirectUrl || AuthSession.makeRedirectUri({ scheme: 'iskconroundrock', path: 'auth' });
}

export function MemberAuthProvider({ children }: PropsWithChildren) {
  const [token, setToken] = useState<AuthSession.TokenResponse | null>(null);
  const [status, setStatus] = useState<AuthStatus>(
    memberIdentityConfigured ? 'loading' : 'disabled',
  );
  const [error, setError] = useState('');

  useEffect(() => {
    let active = true;
    if (!memberIdentityConfigured) {
      return () => {
        active = false;
      };
    }
    void (async () => {
      const stored = await readStoredToken();
      if (!active) {
        return;
      }
      if (!stored) {
        setStatus('signed_out');
        return;
      }
      if (AuthSession.TokenResponse.isTokenFresh(stored, 60)) {
        setToken(stored);
        setStatus('signed_in');
        return;
      }
      if (!stored.refreshToken) {
        await storeToken(null);
        if (active) {
          setStatus('signed_out');
        }
        return;
      }
      try {
        const discovery = await AuthSession.fetchDiscoveryAsync(memberOidcIssuer);
        const refreshed = await AuthSession.refreshAsync(
          { clientId: memberOidcClientId, refreshToken: stored.refreshToken, scopes },
          discovery,
        );
        if (!refreshed.refreshToken) {
          refreshed.refreshToken = stored.refreshToken;
        }
        await storeToken(refreshed);
        if (active) {
          setToken(refreshed);
          setStatus('signed_in');
        }
      } catch {
        await storeToken(null);
        if (active) {
          setError('Your member session expired. Please sign in again.');
          setStatus('signed_out');
        }
      }
    })();
    return () => {
      active = false;
    };
  }, []);

  const signIn = useCallback(async () => {
    if (!memberIdentityConfigured) {
      setError('Member sign-in is not configured in this environment.');
      return;
    }
    setStatus('signing_in');
    setError('');
    try {
      const discovery = await AuthSession.fetchDiscoveryAsync(memberOidcIssuer);
      if (!discovery.authorizationEndpoint || !discovery.tokenEndpoint) {
        throw new Error('The identity provider is missing required endpoints.');
      }
      const callback = redirectUri();
      const request = new AuthSession.AuthRequest({
        clientId: memberOidcClientId,
        redirectUri: callback,
        responseType: AuthSession.ResponseType.Code,
        scopes,
        usePKCE: true,
        codeChallengeMethod: AuthSession.CodeChallengeMethod.S256,
        extraParams: memberOidcAudience ? { audience: memberOidcAudience } : undefined,
      });
      const result = await request.promptAsync(discovery);
      if (result.type !== 'success' || typeof result.params.code !== 'string' || !request.codeVerifier) {
        setStatus('signed_out');
        return;
      }
      const nextToken = await AuthSession.exchangeCodeAsync(
        {
          clientId: memberOidcClientId,
          code: result.params.code,
          redirectUri: callback,
          scopes,
          extraParams: { code_verifier: request.codeVerifier },
        },
        discovery,
      );
      await storeToken(nextToken);
      setToken(nextToken);
      setStatus('signed_in');
    } catch {
      setError('Secure member sign-in could not be completed. Please try again.');
      setStatus('error');
    }
  }, []);

  const signOut = useCallback(async () => {
    const current = token;
    setToken(null);
    setError('');
    setStatus(memberIdentityConfigured ? 'signed_out' : 'disabled');
    await storeToken(null);
    if (!memberIdentityConfigured || !current) {
      return;
    }
    try {
      const discovery = await AuthSession.fetchDiscoveryAsync(memberOidcIssuer);
      const revocationToken = current.refreshToken || current.accessToken;
      if (discovery.revocationEndpoint && revocationToken) {
        await AuthSession.revokeAsync(
          { clientId: memberOidcClientId, token: revocationToken },
          discovery,
        );
      }
    } catch {
      // Local sign-out still succeeds. Short-lived access tokens expire within 15 minutes.
    }
  }, [token]);

  const value = useMemo<MemberAuthContextValue>(
    () => ({
      configured: memberIdentityConfigured,
      status,
      accessToken: token?.accessToken || '',
      error,
      signIn,
      signOut,
    }),
    [error, signIn, signOut, status, token?.accessToken],
  );

  return <MemberAuthContext.Provider value={value}>{children}</MemberAuthContext.Provider>;
}

export function useMemberAuth(): MemberAuthContextValue {
  const context = useContext(MemberAuthContext);
  if (!context) {
    throw new Error('useMemberAuth must be used inside MemberAuthProvider.');
  }
  return context;
}
