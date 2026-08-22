import { Text, View } from 'react-native';

import {
  ActionButton,
  BrandHeader,
  MetaLine,
  Screen,
  SectionHeading,
  StatusBanner,
  SurfaceCard,
  memberStyles,
} from '@/components/member-ui';
import { Brand, Fonts, Spacing } from '@/constants/theme';
import { joinUrl, memberAuthUrl, websiteUrl } from '@/features/operations/api';

export default function AccountScreen() {
  const identityReady = memberAuthUrl !== '';

  return (
    <Screen>
      <BrandHeader
        eyebrow="YOUR TEMPLE CONNECTION"
        title="Member account"
        description="A private place for your registrations, seva commitments, preferences, and contribution history."
      />

      {!identityReady ? (
        <StatusBanner kind="notice">
          Member sign-in is intentionally disabled until the production identity and privacy review
          is complete.
        </StatusBanner>
      ) : null}

      <View style={memberStyles.stack}>
        <SectionHeading eyebrow="Private to you" title="What your account will include" />
        <SurfaceCard>
          <MetaLine symbol="✓">Your mutually approved household group</MetaLine>
          <MetaLine symbol="✓">Updates and resources from your linked Vidya classes</MetaLine>
          <MetaLine symbol="✓">Your program and festival registrations</MetaLine>
          <MetaLine symbol="✓">Your seva commitments and completed service</MetaLine>
          <MetaLine symbol="✓">Your contact and communication preferences</MetaLine>
          <MetaLine symbol="✓">Your contribution history and available receipts</MetaLine>
          <MetaLine symbol="✓">Your family information after safety review</MetaLine>
        </SurfaceCard>
      </View>

      <View style={memberStyles.stack}>
        <SectionHeading eyebrow="Security preview" title="Family connections" />
        <SurfaceCard accent>
          <Text style={styles.signInTitle}>No one is added silently</Text>
          <Text style={memberStyles.cardText}>
            An adult member sends an invitation, the other adult accepts from their own account, and
            a nominated devotee-care coordinator reviews it. Child and guardianship changes remain a
            staff-only process.
          </Text>
          <View style={memberStyles.tagRow}>
            <MetaLine symbol="1">Signed-in request</MetaLine>
            <MetaLine symbol="2">Family member consent</MetaLine>
            <MetaLine symbol="3">Staff approval</MetaLine>
          </View>
        </SurfaceCard>
      </View>

      <SurfaceCard accent>
        <Text style={styles.signInTitle}>{identityReady ? 'Member sign-in' : 'Sign-in coming next'}</Text>
        <Text style={memberStyles.cardText}>
          The app will use a dedicated secure member login. It will not reuse nominated staff
          sessions or expose the administrative CRM.
        </Text>
        <ActionButton
          label={identityReady ? 'Sign in securely' : 'Not available yet'}
          href={memberAuthUrl || undefined}
          disabled={!identityReady}
        />
      </SurfaceCard>

      <View style={memberStyles.stack}>
        <SectionHeading eyebrow="Stay connected" title="Before sign-in launches" />
        <SurfaceCard>
          <Text style={memberStyles.cardText}>
            You can still join temple email or WhatsApp updates and use all approved public forms.
          </Text>
          <View style={memberStyles.buttonRow}>
            <ActionButton label="Stay Connected" href={joinUrl} />
            <ActionButton label="Temple website" href={websiteUrl} variant="quiet" />
          </View>
        </SurfaceCard>
      </View>
    </Screen>
  );
}

const styles = {
  signInTitle: {
    color: Brand.maroon,
    fontFamily: Fonts.serif,
    fontSize: 27,
    fontWeight: '700' as const,
    marginBottom: Spacing.one,
  },
};
