export type HouseholdStatus = 'approved' | 'pending_member' | 'pending_staff';

export type HouseholdItem = {
  id: string;
  name: string;
  relationship: string;
  status: HouseholdStatus;
  updatedAt: string;
  note?: string;
};

export type MemberClassUpdate = {
  id: string;
  programId: string;
  programTitle: string;
  title: string;
  summary: string;
  updateType: 'announcement' | 'assignment' | 'resource' | 'schedule' | 'cancellation';
  dueOn: string;
  resourceUrl: string;
  updatedAt: string;
};

export type MemberActivity = {
  id: string;
  kind: 'registration' | 'volunteer_signup' | 'pledge';
  title: string;
  status: string;
  updatedAt: string;
  offeringId?: string;
  hours?: number;
  amount?: number;
  currency?: string;
  receiptReference?: string;
};

export type MemberPreferences = {
  classReminders: boolean;
  eventReminders: boolean;
  sevaReminders: boolean;
  householdUpdates: boolean;
};

export type MemberServiceRequest = {
  id: string;
  requestType: 'profile_correction' | 'privacy_question' | 'account_deletion';
  status: 'submitted' | 'in_review' | 'completed' | 'declined';
  updatedAt: string;
};

export type MemberSnapshot = {
  schemaVersion: 1;
  member: {
    crmPersonId: number;
    name: string;
    email: string;
  };
  household: {
    approved: HouseholdItem[];
    incoming: HouseholdItem[];
    outgoing: HouseholdItem[];
  };
  classUpdates: MemberClassUpdate[];
  activity: MemberActivity[];
  preferences: MemberPreferences;
  serviceRequests: MemberServiceRequest[];
};

export type HouseholdInvitationInput = {
  inviteeEmail: string;
  relationship: 'spouse' | 'parent' | 'adult-child' | 'sibling' | 'guardian' | 'other';
  note: string;
  adultAccountConfirmed: true;
};

export type ServiceRequestInput = {
  requestType: MemberServiceRequest['requestType'];
  details: string;
};
