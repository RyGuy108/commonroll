import { useState } from 'react';
import { StyleSheet, Switch, Text, View } from 'react-native';

import {
  ActionButton,
  BrandHeader,
  Screen,
  SectionHeading,
  StatusBanner,
  SurfaceCard,
  Tag,
  memberStyles,
} from '@/components/member-ui';
import { Brand, Fonts, Spacing } from '@/constants/theme';
import { useMemberData } from '@/features/member/member-data';
import type { MemberPreferences } from '@/features/member/member-types';

const preferenceOptions: {
  key: keyof MemberPreferences;
  title: string;
  description: string;
}[] = [
  { key: 'classReminders', title: 'Vidya class reminders', description: 'Assignments, resources, and class schedule updates.' },
  { key: 'eventReminders', title: 'Program reminders', description: 'Updates for programs and events linked to your account.' },
  { key: 'sevaReminders', title: 'Seva reminders', description: 'Reminders about your upcoming volunteer commitments.' },
  { key: 'householdUpdates', title: 'Household updates', description: 'Invitation responses and staff-review status changes.' },
];

export default function PreferencesScreen() {
  const { snapshot, source, error, loading, saving, refresh, savePreferences } = useMemberData();
  const [changes, setChanges] = useState<Partial<MemberPreferences>>({});
  const [saved, setSaved] = useState(false);
  const preferences = { ...snapshot.preferences, ...changes };

  const update = (key: keyof MemberPreferences, value: boolean) => {
    setSaved(false);
    setChanges((current) => ({ ...current, [key]: value }));
  };

  const submit = async () => {
    setSaved(false);
    if (await savePreferences(preferences)) {
      setChanges({});
      setSaved(true);
    }
  };

  return (
    <Screen refreshing={loading} onRefresh={refresh}>
      <BrandHeader
        eyebrow="PRIVATE MEMBER HUB"
        title="Reminder preferences"
        description="Choose which private in-app updates are most useful to you."
      />
      <StatusBanner kind={source === 'live' ? 'live' : 'preview'}>
        {source === 'live'
          ? 'Your selections are linked only to your verified CRM member record.'
          : 'Fictional preview only. Preference controls unlock after secure sign-in is configured.'}
      </StatusBanner>
      {error ? <StatusBanner kind="notice">{error}</StatusBanner> : null}
      {saved ? <StatusBanner kind="live">Your reminder preferences were saved.</StatusBanner> : null}

      <View style={memberStyles.stack}>
        <SectionHeading eyebrow="In-app reminders" title="What should I see?" />
        <SurfaceCard accent>
          {preferenceOptions.map((option) => (
            <View key={option.key} style={styles.preferenceRow}>
              <View style={styles.preferenceCopy}>
                <Text style={styles.preferenceTitle}>{option.title}</Text>
                <Text style={styles.preferenceDescription}>{option.description}</Text>
              </View>
              <Switch
                accessibilityLabel={option.title}
                disabled={source !== 'live' || saving}
                onValueChange={(value) => update(option.key, value)}
                thumbColor={Brand.white}
                trackColor={{ false: Brand.line, true: Brand.maroon }}
                value={preferences[option.key]}
              />
            </View>
          ))}
          <ActionButton
            label={saving ? 'Saving…' : 'Save preferences'}
            disabled={source !== 'live' || saving}
            onPress={() => void submit()}
          />
        </SurfaceCard>
      </View>

      <SurfaceCard>
        <Tag>Communication consent stays separate</Tag>
        <Text style={memberStyles.cardText}>
          These settings control member-app reminders. Email and WhatsApp subscriptions keep their
          own consent and opt-out records in the CRM, so turning off an app reminder cannot silently
          change a communication subscription.
        </Text>
      </SurfaceCard>
    </Screen>
  );
}

const styles = StyleSheet.create({
  preferenceRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: Spacing.four,
    borderBottomWidth: 1,
    borderBottomColor: Brand.line,
    paddingVertical: Spacing.three,
  },
  preferenceCopy: { flex: 1, gap: Spacing.one },
  preferenceTitle: { color: Brand.ink, fontFamily: Fonts.sans, fontSize: 15, fontWeight: '800' },
  preferenceDescription: { color: Brand.muted, fontFamily: Fonts.sans, fontSize: 13, lineHeight: 19 },
});
