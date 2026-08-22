import type { ReactNode } from 'react';
import { useMemo, useState } from 'react';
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
import type { HouseholdInvitationInput, HouseholdItem } from '@/features/member/member-types';

const relationships: { value: HouseholdInvitationInput['relationship']; label: string }[] = [
  { value: 'spouse', label: 'Spouse' },
  { value: 'parent', label: 'Parent' },
  { value: 'adult-child', label: 'Adult child' },
  { value: 'sibling', label: 'Sibling' },
  { value: 'guardian', label: 'Guardian' },
  { value: 'other', label: 'Other' },
];

export default function HouseholdScreen() {
  const { snapshot, source, error, loading, saving, refresh, inviteHouseholdMember, respondToHousehold } =
    useMemberData();
  const [email, setEmail] = useState('');
  const [note, setNote] = useState('');
  const [relationship, setRelationship] = useState<HouseholdInvitationInput['relationship']>('spouse');
  const [adultConfirmed, setAdultConfirmed] = useState(false);
  const [notice, setNotice] = useState('');
  const canSubmit = source === 'live' && adultConfirmed && email.trim().includes('@') && !saving;

  const pendingCount = useMemo(
    () => snapshot.household.incoming.length + snapshot.household.outgoing.length,
    [snapshot.household.incoming.length, snapshot.household.outgoing.length],
  );

  const invite = async () => {
    if (!canSubmit) return;
    const saved = await inviteHouseholdMember({
      inviteeEmail: email.trim(),
      relationship,
      note: note.trim(),
      adultAccountConfirmed: true,
    });
    if (saved) {
      setEmail('');
      setNote('');
      setAdultConfirmed(false);
      setNotice('Invitation sent for the other adult and temple staff to review.');
    }
  };

  const respond = async (id: string, decision: 'accept' | 'decline' | 'cancel') => {
    setNotice('');
    if (await respondToHousehold(id, decision)) {
      setNotice(
        decision === 'accept'
          ? 'Invitation accepted and sent for staff review.'
          : decision === 'cancel'
            ? 'Invitation cancelled.'
            : 'Invitation declined.',
      );
    }
  };

  return (
    <Screen refreshing={loading} onRefresh={refresh}>
      <BrandHeader
        eyebrow="PRIVATE MEMBER HUB"
        title="My household"
        description="See approved family connections and safely invite another adult to join your household."
      />
      <StatusBanner kind={source === 'live' ? 'live' : 'preview'}>
        {source === 'live'
          ? `Secure household view for ${snapshot.member.name}. Changes are recorded for review.`
          : 'Fictional preview only. Sign in is required before invitations or responses can be submitted.'}
      </StatusBanner>
      {error ? <StatusBanner kind="notice">{error}</StatusBanner> : null}
      {notice ? <StatusBanner kind="live">{notice}</StatusBanner> : null}

      <View style={memberStyles.stack}>
        <SectionHeading
          eyebrow="Approved connections"
          title="My family"
          action={<Tag>{snapshot.household.approved.length} connected</Tag>}
        />
        {snapshot.household.approved.length ? (
          snapshot.household.approved.map((item) => <HouseholdCard key={item.id} item={item} />)
        ) : (
          <EmptyState title="No family links yet" message="Approved household connections will appear here." />
        )}
      </View>

      <View style={memberStyles.stack}>
        <SectionHeading
          eyebrow="Mutual consent"
          title="Pending invitations"
          action={<Tag>{pendingCount} pending</Tag>}
        />
        {snapshot.household.incoming.map((item) => (
          <HouseholdCard key={item.id} item={item}>
            <Text style={styles.smallPrint}>
              Accepting sends this connection to nominated temple staff for a final identity review.
            </Text>
            <View style={memberStyles.buttonRow}>
              <ActionButton
                label="Accept"
                onPress={() => void respond(item.id, 'accept')}
                disabled={source !== 'live' || saving}
              />
              <ActionButton
                label="Decline"
                variant="secondary"
                onPress={() => void respond(item.id, 'decline')}
                disabled={source !== 'live' || saving}
              />
            </View>
          </HouseholdCard>
        ))}
        {snapshot.household.outgoing.map((item) => (
          <HouseholdCard key={item.id} item={item}>
            <View style={memberStyles.buttonRow}>
              <ActionButton
                label="Cancel invitation"
                variant="secondary"
                onPress={() => void respond(item.id, 'cancel')}
                disabled={source !== 'live' || saving}
              />
            </View>
          </HouseholdCard>
        ))}
        {!pendingCount ? (
          <EmptyState title="Nothing waiting" message="New invitations and staff reviews will appear here." />
        ) : null}
      </View>

      <View style={memberStyles.stack}>
        <SectionHeading eyebrow="Adult accounts only" title="Invite a family member" />
        <SurfaceCard accent>
          <Text style={memberStyles.cardText}>
            Enter the email used by the other adult&apos;s own member account. They must accept, and
            nominated temple staff must confirm the match. Children are added only by staff so their
            personal information is never exposed through an email lookup.
          </Text>
          <Text style={styles.label}>Family member&apos;s email</Text>
          <TextInput
            accessibilityLabel="Family member email"
            autoCapitalize="none"
            autoComplete="email"
            keyboardType="email-address"
            onChangeText={setEmail}
            placeholder="family@example.com"
            placeholderTextColor={Brand.muted}
            style={styles.input}
            value={email}
          />
          <Text style={styles.label}>Relationship</Text>
          <View style={styles.choiceRow}>
            {relationships.map((option) => (
              <Pressable
                accessibilityRole="button"
                key={option.value}
                onPress={() => setRelationship(option.value)}
                style={[styles.choice, relationship === option.value && styles.choiceSelected]}>
                <Text
                  style={[
                    styles.choiceText,
                    relationship === option.value && styles.choiceTextSelected,
                  ]}>
                  {option.label}
                </Text>
              </Pressable>
            ))}
          </View>
          <Text style={styles.label}>Optional note for the reviewer</Text>
          <TextInput
            accessibilityLabel="Optional reviewer note"
            maxLength={500}
            multiline
            onChangeText={setNote}
            placeholder="For example: We recently moved to the same address."
            placeholderTextColor={Brand.muted}
            style={[styles.input, styles.textArea]}
            value={note}
          />
          <Pressable
            accessibilityRole="checkbox"
            accessibilityState={{ checked: adultConfirmed }}
            onPress={() => setAdultConfirmed((value) => !value)}
            style={styles.confirmRow}>
            <View style={[styles.checkbox, adultConfirmed && styles.checkboxSelected]}>
              <Text style={styles.checkmark}>{adultConfirmed ? '✓' : ''}</Text>
            </View>
            <Text style={styles.confirmText}>
              I confirm this person is an adult with their own member account and I have permission to
              send this invitation.
            </Text>
          </Pressable>
          <ActionButton
            label={saving ? 'Saving…' : 'Send secure invitation'}
            onPress={() => void invite()}
            disabled={!canSubmit}
          />
        </SurfaceCard>
      </View>

      <SurfaceCard>
        <Tag>Privacy guardrails</Tag>
        <MetaLine symbol="✓">No member directory or email search is exposed.</MetaLine>
        <MetaLine symbol="✓">Both adults consent before a staff identity review.</MetaLine>
        <MetaLine symbol="✓">Members can cancel pending invitations; all changes are auditable.</MetaLine>
      </SurfaceCard>
    </Screen>
  );
}

function HouseholdCard({ item, children }: { item: HouseholdItem; children?: ReactNode }) {
  const status = item.status.replace('_', ' ');
  return (
    <SurfaceCard>
      <View style={styles.cardTop}>
        <View style={styles.cardCopy}>
          <Text style={memberStyles.cardTitle}>{item.name}</Text>
          <Text style={memberStyles.cardText}>{item.relationship.replace('-', ' ')}</Text>
        </View>
        <Tag>{status}</Tag>
      </View>
      {item.note ? <MetaLine symbol="✦">{item.note}</MetaLine> : null}
      {children}
    </SurfaceCard>
  );
}

const styles = StyleSheet.create({
  cardTop: { flexDirection: 'row', alignItems: 'flex-start', gap: Spacing.three },
  cardCopy: { flex: 1 },
  label: { color: Brand.ink, fontFamily: Fonts.sans, fontSize: 13, fontWeight: '800' },
  input: {
    minHeight: 48,
    borderWidth: 1,
    borderColor: Brand.line,
    borderRadius: Radius.small,
    backgroundColor: Brand.white,
    color: Brand.ink,
    fontFamily: Fonts.sans,
    fontSize: 15,
    paddingHorizontal: Spacing.four,
    paddingVertical: Spacing.three,
  },
  textArea: { minHeight: 96, textAlignVertical: 'top' },
  choiceRow: { flexDirection: 'row', flexWrap: 'wrap', gap: Spacing.two },
  choice: {
    borderWidth: 1,
    borderColor: Brand.line,
    borderRadius: Radius.pill,
    paddingHorizontal: Spacing.three,
    paddingVertical: Spacing.two,
  },
  choiceSelected: { backgroundColor: Brand.maroon, borderColor: Brand.maroon },
  choiceText: { color: Brand.ink, fontFamily: Fonts.sans, fontSize: 12, fontWeight: '700' },
  choiceTextSelected: { color: Brand.white },
  confirmRow: { flexDirection: 'row', alignItems: 'flex-start', gap: Spacing.three },
  checkbox: {
    width: 24,
    height: 24,
    borderWidth: 2,
    borderColor: Brand.maroon,
    borderRadius: 6,
    alignItems: 'center',
    justifyContent: 'center',
  },
  checkboxSelected: { backgroundColor: Brand.maroon },
  checkmark: { color: Brand.white, fontSize: 15, fontWeight: '900' },
  confirmText: { flex: 1, color: Brand.ink, fontFamily: Fonts.sans, fontSize: 13, lineHeight: 20 },
  smallPrint: { color: Brand.muted, fontFamily: Fonts.sans, fontSize: 12, lineHeight: 18 },
});
