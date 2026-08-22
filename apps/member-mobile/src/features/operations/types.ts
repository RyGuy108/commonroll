export type PublicRecordKind =
  | 'event'
  | 'program'
  | 'volunteer_shift'
  | 'fundraising_campaign'
  | 'site_content';

export type PublicRecordData = {
  title: string;
  summary?: string;
  status?: string;
  startAt?: string;
  endAt?: string;
  location?: string;
  recurrence?: string;
  ageRange?: string;
  learningTrack?: 'general' | 'gopal-vidya' | 'govinda-vidya' | 'gauranga-vidya';
  term?: string;
  schedule?: string;
  instructor?: string;
  resourceUrl?: string;
  eventName?: string;
  skill?: string;
  capacity?: number;
  goal?: number;
  currency?: string;
  allowedMethods?: string;
  contentType?: string;
  linkUrl?: string;
  publishStart?: string;
  publishEnd?: string;
};

export type PublicRecord = {
  id: string;
  kind: PublicRecordKind;
  updatedAt: string;
  data: PublicRecordData;
};

export type SiteFeed = {
  schemaVersion: 1;
  generatedAt: string;
  offerings: PublicRecord[];
  sevaOpportunities: PublicRecord[];
  campaigns: PublicRecord[];
  updates: PublicRecord[];
  donorWall: unknown[];
};

export type OperationsFeedResult = {
  feed: SiteFeed;
  source: 'live' | 'preview';
  message?: string;
};
