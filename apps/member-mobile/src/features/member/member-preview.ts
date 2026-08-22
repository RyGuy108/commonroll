import type { MemberSnapshot } from './member-types';

export const memberPreview: MemberSnapshot = {
  schemaVersion: 1,
  member: {
    crmPersonId: 1001,
    name: 'Preview Member',
    email: 'member@example.invalid',
  },
  household: {
    approved: [
      {
        id: 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
        name: 'Ananda Devi Dasi',
        relationship: 'spouse',
        status: 'approved',
        updatedAt: '2026-08-21T14:00:00Z',
      },
    ],
    incoming: [],
    outgoing: [
      {
        id: 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
        name: 'Invited family member',
        relationship: 'sibling',
        status: 'pending_staff',
        updatedAt: '2026-08-21T15:00:00Z',
      },
    ],
  },
  classUpdates: [
    {
      id: 'cccccccc-cccc-4ccc-8ccc-cccccccccccc',
      programId: '22222222-2222-4222-8222-222222222222',
      programTitle: 'Gopal Vidya',
      title: 'Bring your activity workbook',
      summary: 'Please bring the approved workbook and complete pages 6–8 before the next class.',
      updateType: 'assignment',
      dueOn: '2026-08-30',
      resourceUrl: 'https://www.roundrockiskcon.com/',
      updatedAt: '2026-08-21T16:00:00Z',
    },
    {
      id: 'dddddddd-dddd-4ddd-8ddd-dddddddddddd',
      programId: '66666666-6666-4666-8666-666666666666',
      programTitle: 'Govinda Vidya',
      title: 'Class begins 15 minutes earlier',
      summary: 'This week only, class begins 15 minutes earlier because of the festival schedule.',
      updateType: 'schedule',
      dueOn: '',
      resourceUrl: '',
      updatedAt: '2026-08-20T16:00:00Z',
    },
  ],
  activity: [
    {
      id: 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee',
      kind: 'registration',
      title: 'Gopal Vidya',
      status: 'enrolled',
      offeringId: '22222222-2222-4222-8222-222222222222',
      updatedAt: '2026-08-18T13:00:00Z',
    },
    {
      id: 'ffffffff-ffff-4fff-8fff-ffffffffffff',
      kind: 'volunteer_signup',
      title: 'Sunday Feast prasadam seva',
      status: 'completed',
      hours: 4,
      updatedAt: '2026-08-17T20:00:00Z',
    },
    {
      id: '12121212-1212-4212-8212-121212121212',
      kind: 'pledge',
      title: 'Support Temple Service',
      status: 'receipted',
      amount: 51,
      currency: 'USD',
      receiptReference: 'PREVIEW-RECEIPT-51',
      updatedAt: '2026-08-16T20:00:00Z',
    },
  ],
  preferences: {
    classReminders: true,
    eventReminders: true,
    sevaReminders: true,
    householdUpdates: true,
  },
  serviceRequests: [
    {
      id: '34343434-3434-4434-8434-343434343434',
      requestType: 'profile_correction',
      status: 'in_review',
      updatedAt: '2026-08-19T18:00:00Z',
    },
  ],
};
