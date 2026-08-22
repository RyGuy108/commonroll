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
import { websiteUrl } from '@/features/operations/api';
import { recordLabel, recordSchedule } from '@/features/operations/formatters';
import { useOperationsFeed } from '@/features/operations/use-operations-feed';

export default function HomeScreen() {
  const router = useRouter();
  const { feed, source, message, isLoading, refresh } = useOperationsFeed();
  const featured = feed.offerings.slice(0, 2);
  const updates = feed.updates.slice(0, 2);

  return (
    <Screen refreshing={isLoading} onRefresh={refresh}>
      <BrandHeader
        eyebrow="TEMPLE COMMUNITY"
        title="Hare Krishna"
        description="Programs, seva, announcements, and ways to stay connected with ISKCON of Round Rock."
      />

      <StatusBanner kind={source === 'live' ? 'live' : 'preview'}>
        {source === 'live'
          ? 'Showing current information published by temple coordinators.'
          : message || 'Showing preview content while the live service connects.'}
      </StatusBanner>

      <View style={styles.quickGrid}>
        <QuickAction
          symbol="✦"
          title="Programs"
          subtitle="Classes and events"
          onPress={() => router.push('/programs')}
        />
        <QuickAction
          symbol="♡"
          title="Offer seva"
          subtitle="Volunteer opportunities"
          onPress={() => router.push('/seva')}
        />
        <QuickAction
          symbol="○"
          title="My temple"
          subtitle="Private member hub"
          onPress={() => router.push('/account')}
        />
      </View>

      <View style={memberStyles.stack}>
        <SectionHeading eyebrow="What's happening" title="Temple programs" />
        {featured.map((record) => (
          <SurfaceCard key={record.id} accent>
            <View style={memberStyles.tagRow}>
              <Tag>{recordLabel(record)}</Tag>
              {source === 'preview' ? <Tag>Preview</Tag> : null}
            </View>
            <Text style={memberStyles.cardTitle}>{record.data.title}</Text>
            {record.data.summary ? (
              <Text style={memberStyles.cardText}>{record.data.summary}</Text>
            ) : null}
            {recordSchedule(record) ? (
              <MetaLine symbol="◷">{recordSchedule(record)}</MetaLine>
            ) : null}
            {record.data.location ? <MetaLine symbol="⌖">{record.data.location}</MetaLine> : null}
          </SurfaceCard>
        ))}
        <ActionButton
          label="See all programs"
          variant="secondary"
          onPress={() => router.push('/programs')}
        />
      </View>

      {updates.length > 0 ? (
        <View style={memberStyles.stack}>
          <SectionHeading eyebrow="From the temple" title="Announcements" />
          {updates.map((record) => (
            <SurfaceCard key={record.id}>
              <Tag>{recordLabel(record)}</Tag>
              <Text style={memberStyles.cardTitle}>{record.data.title}</Text>
              {record.data.summary ? (
                <Text style={memberStyles.cardText}>{record.data.summary}</Text>
              ) : null}
              {record.data.linkUrl ? (
                <ActionButton label="Learn more" href={record.data.linkUrl} variant="quiet" />
              ) : null}
            </SurfaceCard>
          ))}
        </View>
      ) : null}

      <SurfaceCard>
        <Text style={styles.visitTitle}>Planning a visit?</Text>
        <Text style={memberStyles.cardText}>
          View the temple address, current public information, and contact details on the official
          website.
        </Text>
        <ActionButton label="Visit temple website" href={websiteUrl} />
      </SurfaceCard>
    </Screen>
  );
}

function QuickAction({
  symbol,
  title,
  subtitle,
  onPress,
}: {
  symbol: string;
  title: string;
  subtitle: string;
  onPress: () => void;
}) {
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={`${title}: ${subtitle}`}
      onPress={onPress}
      style={({ pressed }) => [styles.quickAction, pressed && styles.quickPressed]}>
      <Text style={styles.quickSymbol}>{symbol}</Text>
      <Text style={styles.quickTitle}>{title}</Text>
      <Text style={styles.quickSubtitle}>{subtitle}</Text>
      <Text style={styles.quickArrow}>→</Text>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  quickGrid: { flexDirection: 'row', flexWrap: 'wrap', gap: Spacing.three },
  quickAction: {
    flex: 1,
    flexBasis: '29%',
    minWidth: 150,
    minHeight: 152,
    backgroundColor: Brand.paper,
    borderColor: Brand.line,
    borderWidth: 1,
    borderRadius: Radius.medium,
    padding: Spacing.four,
    gap: 5,
  },
  quickPressed: { opacity: 0.78, transform: [{ scale: 0.99 }] },
  quickSymbol: { color: Brand.saffron, fontSize: 27, marginBottom: Spacing.one },
  quickTitle: { color: Brand.maroon, fontFamily: Fonts.serif, fontSize: 21, fontWeight: '700' },
  quickSubtitle: { color: Brand.muted, fontFamily: Fonts.sans, fontSize: 12, lineHeight: 17 },
  quickArrow: { color: Brand.maroon, fontSize: 18, fontWeight: '700', marginTop: 'auto' },
  visitTitle: { color: Brand.maroon, fontFamily: Fonts.serif, fontSize: 26, fontWeight: '700' },
});
