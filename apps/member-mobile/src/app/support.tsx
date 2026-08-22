import { useState } from 'react';
import { Pressable, StyleSheet, Text, TextInput, View } from 'react-native';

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
import { Brand, Fonts, Radius, Spacing } from '@/constants/theme';
import { useMemberData } from '@/features/member/member-data';
import type { MemberServiceRequest, ServiceRequestInput } from '@/features/member/member-types';

const requestOptions: {
  value: ServiceRequestInput['requestType'];
  title: string;
  description: string;
}[] = [
  { value: 'profile_correction', title: 'Correct my profile', description: 'Ask nominated staff to review inaccurate name, phone, address, or other member information.' },
  { value: 'privacy_question', title: 'Ask a privacy question', description: 'Ask how your information is used, protected, retained, or shared.' },
  { value: 'account_deletion', title: 'Request account deletion', description: 'Begin a reviewed deletion process. Records with legal or financial retention duties may need to be retained.' },
];

export default function SupportScreen() {
  const { snapshot, source, error, loading, saving, refresh, submitServiceRequest } = useMemberData();
  const [requestType, setRequestType] = useState<ServiceRequestInput['requestType']>('profile_correction');
  const [details, setDetails] = useState('');
  const [notice, setNotice] = useState('');
  const selected = requestOptions.find((option) => option.value === requestType)!;
  const canSubmit = source === 'live' && details.trim().length >= 10 && !saving;

  const submit = async () => {
    if (!canSubmit) return;
    setNotice('');
    if (await submitServiceRequest({ requestType, details: details.trim() })) {
      setDetails('');
      setNotice('Your request was securely submitted to nominated temple staff.');
    }
  };

  return (
    <Screen refreshing={loading} onRefresh={refresh}>
      <BrandHeader
        eyebrow="MEMBER CARE"
        title="Profile, privacy, and help"
        description="Send a secure request tied to your verified member account and follow its review status."
      />
      <StatusBanner kind={source === 'live' ? 'live' : 'preview'}>
        {source === 'live'
          ? 'Requests are visible only to nominated member-care administrators.'
          : 'Fictional preview only. Requests cannot be submitted without secure member sign-in.'}
      </StatusBanner>
      {error ? <StatusBanner kind="notice">{error}</StatusBanner> : null}
      {notice ? <StatusBanner kind="live">{notice}</StatusBanner> : null}

      <View style={memberStyles.stack}>
        <SectionHeading eyebrow="Secure member request" title="How can we help?" />
        <SurfaceCard accent>
          <View style={styles.options}>
            {requestOptions.map((option) => (
              <Pressable
                accessibilityRole="radio"
                accessibilityState={{ checked: requestType === option.value }}
                key={option.value}
                onPress={() => setRequestType(option.value)}
                style={[styles.option, requestType === option.value && styles.optionSelected]}>
                <Text style={styles.optionTitle}>{option.title}</Text>
                <Text style={styles.optionDescription}>{option.description}</Text>
              </Pressable>
            ))}
          </View>
          <Text style={styles.label}>Details for {selected.title.toLowerCase()}</Text>
          <TextInput
            accessibilityLabel="Request details"
            maxLength={1200}
            multiline
            onChangeText={setDetails}
            placeholder="Tell the member-care team what you need reviewed. Please do not include payment card or bank details."
            placeholderTextColor={Brand.muted}
            style={styles.textArea}
            value={details}
          />
          <Text style={styles.characterNote}>{details.trim().length}/1200 · minimum 10 characters</Text>
          <ActionButton
            label={saving ? 'Submitting…' : 'Submit secure request'}
            disabled={!canSubmit}
            onPress={() => void submit()}
          />
        </SurfaceCard>
      </View>

      <View style={memberStyles.stack}>
        <SectionHeading eyebrow="Review status" title="My requests" />
        {snapshot.serviceRequests.length ? (
          snapshot.serviceRequests.map((request) => (
            <RequestCard key={request.id} request={request} />
          ))
        ) : (
          <EmptyState title="No requests yet" message="Your submitted member-care requests will appear here." />
        )}
      </View>

      <SurfaceCard>
        <Tag>Deletion is reviewed, not instant</Tag>
        <MetaLine symbol="✓">Staff verify identity before changing or deleting a member account.</MetaLine>
        <MetaLine symbol="✓">Legal, safeguarding, or financial records may have retention requirements.</MetaLine>
        <MetaLine symbol="✓">Internal staff notes are never returned to the member app.</MetaLine>
      </SurfaceCard>
    </Screen>
  );
}

function RequestCard({ request }: { request: MemberServiceRequest }) {
  const title = requestOptions.find((option) => option.value === request.requestType)?.title || 'Member request';
  const date = new Date(request.updatedAt);
  const updated = Number.isNaN(date.valueOf())
    ? request.updatedAt
    : new Intl.DateTimeFormat('en-US', { dateStyle: 'medium' }).format(date);
  return (
    <SurfaceCard>
      <View style={styles.requestTop}>
        <Text style={memberStyles.cardTitle}>{title}</Text>
        <Tag>{request.status.replace('_', ' ')}</Tag>
      </View>
      <MetaLine symbol="◷">Updated {updated}</MetaLine>
    </SurfaceCard>
  );
}

const styles = StyleSheet.create({
  options: { gap: Spacing.two },
  option: {
    borderWidth: 1,
    borderColor: Brand.line,
    borderRadius: Radius.small,
    padding: Spacing.four,
    gap: Spacing.one,
  },
  optionSelected: { borderColor: Brand.maroon, backgroundColor: Brand.saffronSoft },
  optionTitle: { color: Brand.maroon, fontFamily: Fonts.sans, fontSize: 14, fontWeight: '800' },
  optionDescription: { color: Brand.muted, fontFamily: Fonts.sans, fontSize: 12, lineHeight: 18 },
  label: { color: Brand.ink, fontFamily: Fonts.sans, fontSize: 13, fontWeight: '800' },
  textArea: {
    minHeight: 140,
    borderWidth: 1,
    borderColor: Brand.line,
    borderRadius: Radius.small,
    backgroundColor: Brand.white,
    color: Brand.ink,
    fontFamily: Fonts.sans,
    fontSize: 15,
    padding: Spacing.four,
    textAlignVertical: 'top',
  },
  characterNote: { color: Brand.muted, fontFamily: Fonts.sans, fontSize: 11, textAlign: 'right' },
  requestTop: { flexDirection: 'row', alignItems: 'flex-start', gap: Spacing.three },
});
