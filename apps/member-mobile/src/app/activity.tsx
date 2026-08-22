import { StyleSheet, Text, View } from 'react-native';

import {
  BrandHeader,
  EmptyState,
  MetaLine,
  Screen,
  SectionHeading,
  StatusBanner,
  SurfaceCard,
  Tag,
  memberStyles,
} from '@/components/member-ui';
import { Brand, Fonts, Spacing } from '@/constants/theme';
import { useMemberData } from '@/features/member/member-data';
import type { MemberActivity } from '@/features/member/member-types';

const sections: { kind: MemberActivity['kind']; eyebrow: string; title: string }[] = [
  { kind: 'registration', eyebrow: 'Programs and classes', title: 'My registrations' },
  { kind: 'volunteer_signup', eyebrow: 'Temple service', title: 'My seva' },
  { kind: 'pledge', eyebrow: 'Private financial history', title: 'My contributions' },
];

export default function ActivityScreen() {
  const { snapshot, source, error, loading, refresh } = useMemberData();
  return (
    <Screen refreshing={loading} onRefresh={refresh}>
      <BrandHeader
        eyebrow="PRIVATE MEMBER HUB"
        title="My activity"
        description="A personal view of program registrations, seva commitments, and contribution references linked to your account."
      />
      <StatusBanner kind={source === 'live' ? 'live' : 'preview'}>
        {source === 'live'
          ? 'This private activity view contains only records linked to your verified member identity.'
          : 'Showing fictional activity for design review. No real registration or donation information is displayed.'}
      </StatusBanner>
      {error ? <StatusBanner kind="notice">{error}</StatusBanner> : null}

      {sections.map((section) => {
        const records = snapshot.activity.filter((record) => record.kind === section.kind);
        return (
          <View key={section.kind} style={memberStyles.stack}>
            <SectionHeading eyebrow={section.eyebrow} title={section.title} />
            {records.length ? (
              records.map((record) => <ActivityCard key={record.id} record={record} />)
            ) : (
              <EmptyState
                title="No records yet"
                message="Activity linked to your member account will appear here."
              />
            )}
          </View>
        );
      })}

      <SurfaceCard>
        <Tag>Privacy note</Tag>
        <Text style={memberStyles.cardText}>
          Contribution amounts and receipt references are visible only after secure sign-in. Payment
          card or bank details are never stored in this app.
        </Text>
      </SurfaceCard>
    </Screen>
  );
}

function ActivityCard({ record }: { record: MemberActivity }) {
  const date = new Date(record.updatedAt);
  const updated = Number.isNaN(date.valueOf())
    ? record.updatedAt
    : new Intl.DateTimeFormat('en-US', { dateStyle: 'medium' }).format(date);
  return (
    <SurfaceCard accent={record.kind === 'pledge'}>
      <View style={styles.cardTop}>
        <Text style={memberStyles.cardTitle}>{record.title}</Text>
        <Tag>{record.status.replace('_', ' ')}</Tag>
      </View>
      <MetaLine symbol="◷">Updated {updated}</MetaLine>
      {typeof record.hours === 'number' ? (
        <MetaLine symbol="♡">{record.hours} seva hours recorded</MetaLine>
      ) : null}
      {typeof record.amount === 'number' ? (
        <MetaLine symbol="$">
          {new Intl.NumberFormat('en-US', {
            style: 'currency',
            currency: record.currency || 'USD',
          }).format(record.amount)}
        </MetaLine>
      ) : null}
      {record.receiptReference ? (
        <View style={styles.receipt}>
          <Text style={styles.receiptLabel}>Receipt reference</Text>
          <Text selectable style={styles.receiptValue}>{record.receiptReference}</Text>
        </View>
      ) : null}
    </SurfaceCard>
  );
}

const styles = StyleSheet.create({
  cardTop: { flexDirection: 'row', alignItems: 'flex-start', gap: Spacing.three },
  receipt: { borderTopWidth: 1, borderTopColor: Brand.line, paddingTop: Spacing.three },
  receiptLabel: {
    color: Brand.muted,
    fontFamily: Fonts.sans,
    fontSize: 10,
    fontWeight: '800',
    letterSpacing: 1,
    textTransform: 'uppercase',
  },
  receiptValue: { color: Brand.ink, fontFamily: Fonts.mono, fontSize: 13, marginTop: Spacing.one },
});
