import type { Href } from 'expo-router';
import { useRouter } from 'expo-router';
import { Pressable, StyleSheet, Text, View } from 'react-native';

import {
  ActionButton,
  BrandHeader,
  MetaLine,
  Screen,
  SectionHeading,
  StatusBanner,
  SurfaceCard,
  Tag,
  memberStyles,
} from '@/components/member-ui';
import { Brand, Fonts, Radius, Spacing } from '@/constants/theme';
import { useMemberAuth } from '@/features/member/member-auth';
import { useMemberData } from '@/features/member/member-data';
import { joinUrl, websiteUrl } from '@/features/operations/api';

export default function AccountScreen() {
  const router = useRouter();
  const auth = useMemberAuth();
  const { snapshot, source, error, loading, refresh } = useMemberData();
  const registrations = snapshot.activity.filter((item) => item.kind === 'registration').length;
  const seva = snapshot.activity.filter((item) => item.kind === 'volunteer_signup').length;

  return (
    <Screen refreshing={loading} onRefresh={refresh}>
      <BrandHeader
        eyebrow="PRIVATE MEMBER HUB"
        title="My temple"
        description="Your household, Vidya updates, registrations, seva, preferences, contributions, and privacy requests in one place."
      />

      <StatusBanner kind={source === 'live' ? 'live' : 'preview'}>
        {source === 'live'
          ? `Signed in as ${snapshot.member.name}. Only information linked to this account is shown.`
          : 'Showing fictional member preview data. Sign-in and changes remain locked until production identity is configured.'}
      </StatusBanner>
      {error || auth.error ? (
        <StatusBanner kind="notice">{error || auth.error}</StatusBanner>
      ) : null}

      <View style={styles.summaryGrid}>
        <SummaryMetric value={snapshot.household.approved.length} label="Household" />
        <SummaryMetric value={snapshot.classUpdates.length} label="Class updates" />
        <SummaryMetric value={registrations} label="Registrations" />
        <SummaryMetric value={seva} label="Seva records" />
      </View>

      <View style={memberStyles.stack}>
        <SectionHeading eyebrow="Member services" title="Everything connected to you" />
        <FeatureLink
          symbol="⌂"
          title="My household"
          description="Invite an adult family member, respond to requests, and see approved connections."
          badge={`${snapshot.household.incoming.length} waiting`}
          onPress={() => router.push('/household' as Href)}
        />
        <FeatureLink
          symbol="◇"
          title="Classes and updates"
          description="Announcements, assignments, schedule changes, and approved resources from linked Vidya classes."
          badge={`${snapshot.classUpdates.length} updates`}
          onPress={() => router.push('/learning')}
        />
        <FeatureLink
          symbol="▤"
          title="My activity"
          description="Program registrations, seva commitments and hours, contributions, and receipt references."
          badge={`${snapshot.activity.length} records`}
          onPress={() => router.push('/activity' as Href)}
        />
        <FeatureLink
          symbol="◉"
          title="Reminder preferences"
          description="Choose which in-app class, event, seva, and household reminders you want."
          onPress={() => router.push('/preferences' as Href)}
        />
        <FeatureLink
          symbol="?"
          title="Profile, privacy, and help"
          description="Request a correction, ask a privacy question, or begin an account-deletion review."
          badge={`${snapshot.serviceRequests.length} requests`}
          onPress={() => router.push('/support' as Href)}
        />
      </View>

      <SurfaceCard accent>
        <View style={memberStyles.tagRow}>
          <Tag>{auth.configured ? 'PKCE protected' : 'Configuration required'}</Tag>
          <Tag>No staff access</Tag>
        </View>
        <Text style={styles.signInTitle}>
          {auth.status === 'signed_in' ? 'Secure member session active' : 'Member sign-in'}
        </Text>
        <Text style={memberStyles.cardText}>
          The app uses a dedicated OpenID Connect authorization-code flow with PKCE and encrypted
          device storage. It never reuses a nominated staff session or embeds an administrator key.
        </Text>
        <View style={memberStyles.buttonRow}>
          {auth.status === 'signed_in' ? (
            <ActionButton label="Sign out" onPress={() => void auth.signOut()} variant="secondary" />
          ) : (
            <ActionButton
              label={auth.status === 'signing_in' ? 'Opening secure sign-in…' : 'Sign in securely'}
              onPress={() => void auth.signIn()}
              disabled={!auth.configured || auth.status === 'signing_in'}
            />
          )}
        </View>
      </SurfaceCard>

      <View style={memberStyles.stack}>
        <SectionHeading eyebrow="Public connections" title="Stay connected" />
        <SurfaceCard>
          <MetaLine symbol="✓">Join approved temple email or WhatsApp updates</MetaLine>
          <MetaLine symbol="✓">Open the public temple website and registration forms</MetaLine>
          <View style={memberStyles.buttonRow}>
            <ActionButton label="Stay Connected" href={joinUrl} />
            <ActionButton label="Temple website" href={websiteUrl} variant="quiet" />
          </View>
        </SurfaceCard>
      </View>
    </Screen>
  );
}

function SummaryMetric({ value, label }: { value: number; label: string }) {
  return (
    <View style={styles.metric}>
      <Text style={styles.metricValue}>{value}</Text>
      <Text style={styles.metricLabel}>{label}</Text>
    </View>
  );
}

function FeatureLink({
  symbol,
  title,
  description,
  badge,
  onPress,
}: {
  symbol: string;
  title: string;
  description: string;
  badge?: string;
  onPress: () => void;
}) {
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={`${title}. ${description}`}
      onPress={onPress}
      style={({ pressed }) => [styles.featureLink, pressed && styles.pressed]}>
      <Text style={styles.featureSymbol}>{symbol}</Text>
      <View style={styles.featureCopy}>
        <Text style={styles.featureTitle}>{title}</Text>
        <Text style={styles.featureDescription}>{description}</Text>
      </View>
      <View style={styles.featureAside}>
        {badge ? <Text style={styles.featureBadge}>{badge}</Text> : null}
        <Text style={styles.featureArrow}>→</Text>
      </View>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  summaryGrid: { flexDirection: 'row', flexWrap: 'wrap', gap: Spacing.three },
  metric: {
    minWidth: 145,
    flexGrow: 1,
    flexBasis: '44%',
    backgroundColor: Brand.paper,
    borderColor: Brand.line,
    borderWidth: 1,
    borderRadius: Radius.medium,
    padding: Spacing.four,
  },
  metricValue: { color: Brand.maroon, fontFamily: Fonts.serif, fontSize: 30, fontWeight: '700' },
  metricLabel: { color: Brand.muted, fontFamily: Fonts.sans, fontSize: 12, fontWeight: '700' },
  featureLink: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: Spacing.three,
    padding: Spacing.four,
    backgroundColor: Brand.paper,
    borderWidth: 1,
    borderColor: Brand.line,
    borderRadius: Radius.medium,
  },
  pressed: { opacity: 0.76, transform: [{ scale: 0.995 }] },
  featureSymbol: {
    width: 38,
    color: Brand.saffron,
    fontFamily: Fonts.serif,
    fontSize: 26,
    textAlign: 'center',
  },
  featureCopy: { flex: 1, gap: 3 },
  featureTitle: { color: Brand.maroon, fontFamily: Fonts.serif, fontSize: 21, fontWeight: '700' },
  featureDescription: { color: Brand.muted, fontFamily: Fonts.sans, fontSize: 13, lineHeight: 19 },
  featureAside: { alignItems: 'flex-end', gap: Spacing.two },
  featureBadge: { color: Brand.warning, fontFamily: Fonts.sans, fontSize: 10, fontWeight: '800' },
  featureArrow: { color: Brand.maroon, fontSize: 20, fontWeight: '700' },
  signInTitle: {
    color: Brand.maroon,
    fontFamily: Fonts.serif,
    fontSize: 27,
    fontWeight: '700',
    marginBottom: Spacing.one,
  },
});
