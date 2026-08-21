import type { SiteFeed } from './types';

export const previewFeed: SiteFeed = {
  schemaVersion: 1,
  generatedAt: '2026-08-20T12:00:00Z',
  offerings: [
    {
      id: '11111111-1111-4111-8111-111111111111',
      kind: 'event',
      updatedAt: '2026-08-20T12:00:00Z',
      data: {
        title: 'Sunday Feast',
        summary: 'Kirtan, spiritual discussion, arati, and prasadam with the community.',
        schedule: 'Weekly schedule to be confirmed',
        location: 'ISKCON of Round Rock',
        status: 'published',
      },
    },
    {
      id: '22222222-2222-4222-8222-222222222222',
      kind: 'program',
      updatedAt: '2026-08-20T12:00:00Z',
      data: {
        title: 'Bhakti Vidya',
        summary: 'A structured learning experience for children and youth.',
        schedule: 'Term details coming soon',
        ageRange: 'Placement guidance to be confirmed',
        location: 'ISKCON of Round Rock',
        status: 'published',
      },
    },
  ],
  sevaOpportunities: [
    {
      id: '33333333-3333-4333-8333-333333333333',
      kind: 'volunteer_shift',
      updatedAt: '2026-08-20T12:00:00Z',
      data: {
        title: 'Festival Seva',
        summary: 'Help the temple prepare, welcome guests, or serve prasadam.',
        eventName: 'Upcoming temple activities',
        location: 'ISKCON of Round Rock',
        skill: 'All experience levels welcome',
        status: 'open',
      },
    },
  ],
  campaigns: [
    {
      id: '44444444-4444-4444-8444-444444444444',
      kind: 'fundraising_campaign',
      updatedAt: '2026-08-20T12:00:00Z',
      data: {
        title: 'Support Temple Service',
        summary: 'Contribute to approved temple programs and community service.',
        currency: 'USD',
        allowedMethods: 'Approved contribution methods will appear here.',
        status: 'published',
      },
    },
  ],
  updates: [
    {
      id: '55555555-5555-4555-8555-555555555555',
      kind: 'site_content',
      updatedAt: '2026-08-20T12:00:00Z',
      data: {
        title: 'Hare Krishna',
        summary: 'Current temple announcements will appear here after coordinators publish them.',
        contentType: 'announcement',
        status: 'published',
      },
    },
  ],
  donorWall: [],
};
