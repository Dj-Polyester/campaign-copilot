// Data exchanged by the studio and the PHP API.
export type Channel = 'sms' | 'email'
export type CopyField = 'subject' | 'message'
export type View = 'studio' | 'dashboard' | 'tables'
export interface Audience { matched: number; reachable: number; sms: number; email: number }
// The editor stores the validated segment verbatim; its SQL grammar belongs to the backend.
export interface Segment { select: string[]; from: 'users'; [clause: string]: unknown }
export interface SavedDraft {
  brief: string; generatedBrief: string; draft: string; audience: Audience | null
  segment: Segment | null; message: string; subject: string
}
export interface Campaign { id: number; brief: string }
export interface Count { channel: Channel; status: string; total: number }
export interface Progress { channels: Count[]; brief: string; done: boolean }
export interface Page { rows: Record<string, unknown>[]; hasMore: boolean }
export interface Ready { draft: string; subject: string; message: string }
export type DraftEvent =
  | { event: 'retry'; data: { attempt: number; maxAttempts: number } }
  | { event: 'audience'; data: { audience: Audience; segment: Segment } }
  | { event: 'content'; data: { field: CopyField; text: string } }
  | { event: 'ready'; data: Ready }
  | { event: 'failure'; data: { code: string } }
