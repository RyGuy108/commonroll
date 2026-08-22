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
import { useOperationsFeed } from '@/features/operations/use-operations-feed';
import { useMemberData } from '@/features/member/member-data';

const vidyaTracks = [
  { key: 'gopal-vidya', label: 'Gopal Vidya' },
  { key: 'govinda-vidya', label: 'Govinda Vidya' },
  { key: 'gauranga-vidya', label: 'Gauranga Vidya' },
] as const;

export default function LearningScreen() {
  const { feed, source, message, isLoading, refresh } = useOperationsFeed();
  const member = useMemberData();
  const programs = feed.offerings.filter((record) => record.kind === 'program');

  const refreshAll = async () => {
    await Promise.all([refresh(), member.refresh()]);
  };

  return (
    <Screen refreshing={isLoading || member.loading} onRefresh={() => void refreshAll()}>
      <BrandHeader
        eyebrow="BHAKTI VIDYA"
        title="Learn together"
        description="Explore the Gopal, Govinda, and Gauranga Vidya learning paths and stay connected to your class."
      />

      {source === 'preview' ? (
        <StatusBanner kind="preview">
          {message || 'Showing preview content while the live service connects.'}
        </StatusBanner>
      ) : null}

      <View style={memberStyles.stack}>
        <SectionHeading eyebrow="Three learning paths" title="Find your Vidya group" />
        {vidyaTracks.map((track) => {
          const program = programs.find((record) => record.data.learningTrack === track.key);
          return program ? (
            <SurfaceCard key={track.key} accent>
              <View style={memberStyles.tagRow}>
                <Tag>{track.label}</Tag>
                {source === 'preview' ? <Tag>Preview</Tag> : null}
              </View>
              <Text style={memberStyles.cardTitle}>{program.data.title}</Text>
              {program.data.summary ? (
                <Text style={memberStyles.cardText}>{program.data.summary}</Text>
              ) : null}
              {program.data.ageRange ? <MetaLine symbol="◎">{program.data.ageRange}</MetaLine> : null}
              {program.data.schedule ? <MetaLine symbol="◷">{program.data.schedule}</MetaLine> : null}
              {program.data.instructor ? (
                <MetaLine symbol="✦">{program.data.instructor}</MetaLine>
              ) : null}
            </SurfaceCard>
          ) : (
            <EmptyState
              key={track.key}
              title={`${track.label} details are coming`}
              message="A program coordinator will publish placement, schedule, and registration information."
            />
          );
        })}
      </View>

      <View style={memberStyles.stack}>
        <SectionHeading eyebrow="Private to enrolled families" title="My class updates" />
        <StatusBanner kind={member.source === 'live' ? 'live' : 'preview'}>
          {member.source === 'live'
            ? 'Showing updates only from classes linked to your verified member account.'
            : 'Showing fictional enrolled-family updates. Real updates require secure member sign-in.'}
        </StatusBanner>
        {member.error ? <StatusBanner kind="notice">{member.error}</StatusBanner> : null}
        {member.snapshot.classUpdates.length ? (
          member.snapshot.classUpdates.map((update) => (
            <SurfaceCard key={update.id} accent>
              <View style={memberStyles.tagRow}>
                <Tag>{update.programTitle}</Tag>
                <Tag>{update.updateType}</Tag>
              </View>
              <Text style={memberStyles.cardTitle}>{update.title}</Text>
              <Text style={memberStyles.cardText}>{update.summary}</Text>
              {update.dueOn ? <MetaLine symbol="◷">Due {update.dueOn}</MetaLine> : null}
              {update.resourceUrl ? (
                <ActionButton label="Open approved resource" href={update.resourceUrl} variant="secondary" />
              ) : null}
            </SurfaceCard>
          ))
        ) : (
          <EmptyState
            title="No class updates right now"
            message="New announcements, assignments, schedule changes, and resources will appear here."
          />
        )}
      </View>
    </Screen>
  );
}
