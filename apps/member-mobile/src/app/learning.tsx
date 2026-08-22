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

const vidyaTracks = [
  { key: 'gopal-vidya', label: 'Gopal Vidya' },
  { key: 'govinda-vidya', label: 'Govinda Vidya' },
  { key: 'gauranga-vidya', label: 'Gauranga Vidya' },
] as const;

export default function LearningScreen() {
  const { feed, source, message, isLoading, refresh } = useOperationsFeed();
  const programs = feed.offerings.filter((record) => record.kind === 'program');

  return (
    <Screen refreshing={isLoading} onRefresh={refresh}>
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
        <SurfaceCard>
          <Tag>Sign-in protected</Tag>
          <Text style={memberStyles.cardTitle}>Announcements, assignments, and resources</Text>
          <Text style={memberStyles.cardText}>
            After secure member sign-in launches, this area will show only updates for classes linked
            to your member account. Public visitors cannot see enrolled-family messages.
          </Text>
          <ActionButton label="Member sign-in coming next" disabled />
        </SurfaceCard>
      </View>
    </Screen>
  );
}
