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
import { pledgeUrl, volunteerUrl } from '@/features/operations/api';
import { money, recordSchedule } from '@/features/operations/formatters';
import { useOperationsFeed } from '@/features/operations/use-operations-feed';

export default function SevaScreen() {
  const { feed, source, message, isLoading, refresh } = useOperationsFeed();

  return (
    <Screen refreshing={isLoading} onRefresh={refresh}>
      <BrandHeader
        eyebrow="SERVE & SUPPORT"
        title="Offer seva"
        description="Find approved ways to volunteer your time, skills, and support for temple service."
      />

      {source === 'preview' ? (
        <StatusBanner kind="preview">
          {message || 'Showing preview content while the live service connects.'}
        </StatusBanner>
      ) : null}

      <View style={memberStyles.stack}>
        <SectionHeading eyebrow="Volunteer" title="Open seva opportunities" />
        {feed.sevaOpportunities.length === 0 ? (
          <EmptyState
            title="No seva shifts are open"
            message="Please check again as festivals and temple activities are scheduled."
          />
        ) : (
          feed.sevaOpportunities.map((record) => (
            <SurfaceCard key={record.id} accent>
              <View style={memberStyles.tagRow}>
                <Tag>Seva opportunity</Tag>
                {source === 'preview' ? <Tag>Preview</Tag> : null}
              </View>
              <Text style={memberStyles.cardTitle}>{record.data.title}</Text>
              {record.data.eventName ? <MetaLine symbol="✦">{record.data.eventName}</MetaLine> : null}
              {recordSchedule(record) ? (
                <MetaLine symbol="◷">{recordSchedule(record)}</MetaLine>
              ) : null}
              {record.data.location ? <MetaLine symbol="⌖">{record.data.location}</MetaLine> : null}
              {record.data.skill ? <MetaLine symbol="◇">{record.data.skill}</MetaLine> : null}
              <View style={memberStyles.buttonRow}>
                <ActionButton
                  label={source === 'preview' ? 'Preview only' : 'Sign up for seva'}
                  href={volunteerUrl(record.id)}
                  disabled={source === 'preview'}
                />
              </View>
            </SurfaceCard>
          ))
        )}
      </View>

      <View style={memberStyles.stack}>
        <SectionHeading eyebrow="Temple support" title="Seva campaigns" />
        {feed.campaigns.length === 0 ? (
          <EmptyState
            title="No campaign is currently published"
            message="Approved contribution opportunities will appear here when they are ready."
          />
        ) : (
          feed.campaigns.map((record) => {
            const goal = money(record.data.goal, record.data.currency);
            return (
              <SurfaceCard key={record.id}>
                <View style={memberStyles.tagRow}>
                  <Tag>Temple support</Tag>
                  {source === 'preview' ? <Tag>Preview</Tag> : null}
                </View>
                <Text style={memberStyles.cardTitle}>{record.data.title}</Text>
                {record.data.summary ? (
                  <Text style={memberStyles.cardText}>{record.data.summary}</Text>
                ) : null}
                {goal ? <MetaLine symbol="$">Goal: {goal}</MetaLine> : null}
                {record.data.allowedMethods ? (
                  <MetaLine symbol="✓">{record.data.allowedMethods}</MetaLine>
                ) : null}
                <View style={memberStyles.buttonRow}>
                  <ActionButton
                    label={source === 'preview' ? 'Preview only' : 'Support this campaign'}
                    href={pledgeUrl(record.id)}
                    disabled={source === 'preview'}
                  />
                </View>
              </SurfaceCard>
            );
          })
        )}
      </View>
    </Screen>
  );
}
