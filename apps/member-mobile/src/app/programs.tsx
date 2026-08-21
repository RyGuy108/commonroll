import { Text, View } from 'react-native';

import {
  ActionButton,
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
import { registrationUrl } from '@/features/operations/api';
import { recordLabel, recordSchedule } from '@/features/operations/formatters';
import { useOperationsFeed } from '@/features/operations/use-operations-feed';

export default function ProgramsScreen() {
  const { feed, source, message, isLoading, refresh } = useOperationsFeed();

  return (
    <Screen refreshing={isLoading} onRefresh={refresh}>
      <BrandHeader
        eyebrow="PROGRAMS & FESTIVALS"
        title="Learn and celebrate"
        description="Explore approved classes, recurring programs, and upcoming temple events."
      />

      {source === 'preview' ? (
        <StatusBanner kind="preview">
          {message || 'Showing preview content while the live service connects.'}
        </StatusBanner>
      ) : null}

      <View style={memberStyles.stack}>
        <SectionHeading eyebrow="Current offerings" title="Programs and events" />
        {feed.offerings.length === 0 ? (
          <EmptyState
            title="No programs are published"
            message="Please check again after temple coordinators approve the next schedule."
          />
        ) : (
          feed.offerings.map((record) => (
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
              {record.data.ageRange ? <MetaLine symbol="◎">{record.data.ageRange}</MetaLine> : null}
              {record.data.term ? <MetaLine symbol="▤">{record.data.term}</MetaLine> : null}
              <View style={memberStyles.buttonRow}>
                <ActionButton
                  label={source === 'preview' ? 'Preview only' : 'Register'}
                  href={registrationUrl(record.id)}
                  disabled={source === 'preview'}
                />
              </View>
            </SurfaceCard>
          ))
        )}
      </View>
    </Screen>
  );
}
