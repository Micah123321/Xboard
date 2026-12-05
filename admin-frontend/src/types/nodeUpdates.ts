export type Scope = { kind: 'machine'; machine_id: number } | { kind: 'legacy'; node_ids: number[] }
export interface Page<T> { items: T[]; page: number; page_size: number; total: number }
export interface EnrollmentStatus { state: 'starting' | 'retrying' | 'registered' | 'disabled' | 'unsupported'; stage: 'bootstrap' | 'layout' | 'lock' | 'config' | 'authority' | 'enroll' | 'units' | 'poll'; code: string | null; updated_at: string }
export interface Discovery { enrollment_status?: EnrollmentStatus | null; auto_enroll_supported?: boolean; node_id: number; node_name: string; machine_id: number | null; installation_id: string; version: string; os: string; arch: string; last_seen_at: string }
export interface DiscoveryFilters { node_id?: number; machine_id?: number; page_size?: number }
export interface OverviewRow { installation_id: string; installation: Installation | null; discoveries: Discovery[]; nodes: { id: number; name: string; machine_id: number | null }[]; scope_mismatch_node_ids: number[]; last_seen_at: string | null }
export interface OverviewFilters { node_id?: number; machine_id?: number; capability_status?: string; enrollment_status?: 'registered' | 'unregistered' }
export interface SchedulerBlocker {
 batch_id: string; release_version: string; state: 'running' | 'paused' | 'canceling'; manual: boolean;
 queued: number; active: number; uncertain: number; reason: 'batch_running' | 'batch_paused' | 'batch_canceling' | 'task_uncertain'
}
export interface SettingsInput { enabled: boolean; max_concurrency: number; revision: number }
export interface Settings extends SettingsInput { scheduler?: { state: 'disabled' | 'blocked' | 'ready'; blockers: SchedulerBlocker[] } }
export interface Policy { enabled: boolean; target_release_id: string | null; revision: number; follow_latest?: boolean }
export interface BulkPolicyInput { enabled: boolean; installations: { id: string; revision: number }[] }
export interface BulkPolicyResult { items: { id: string; policy: Policy }[]; updated_count: number; global_enabled: boolean }
export interface Artifact { arch: 'amd64' | 'arm64'; component: 'mi-node' | 'xbctl'; https_url: string; sha256: string; size_bytes: number }
export interface ReleaseInput { version: string; os: 'linux'; min_agent_protocol: number; artifacts: Artifact[] }
export interface Release extends ReleaseInput { id: string; published_at: string; revoked_at: string | null }
export interface ReleaseSource { url: string; checked_at: string | null; error: string | null; latest: Release | null }
export interface UpdateStatus { latest_release_id: string | null; latest_version: string | null; available: boolean; status: string }
export interface Installation {
 update?: UpdateStatus;
 id: string; scope: Scope; versions: { mi_node: string | null; xbctl: string | null };
 installed_sha256: { mi_node: string | null; xbctl: string | null };
 runtime: { os: string | null; arch: string | null; init: string | null; container: boolean | null };
 capability: { status: 'supported' | 'unsupported'; reason: string | null };
 last_seen_at: string | null; online: boolean; policy: Policy; active_task_id: string | null; revoked_at: string | null
}
export type TaskState = 'queued' | 'claimed' | 'downloading' | 'verifying_artifacts' | 'installing' | 'verifying' | 'succeeded' | 'failed' | 'canceled' | 'skipped' | 'rolling_back' | 'rolled_back' | 'rollback_failed' | 'uncertain'
export type BatchState = 'running' | 'paused' | 'canceling' | 'completed' | 'canceled'
export interface InstallationSummary { id: string; scope: Scope; node_count: number; nodes: { id: number; name: string }[]; online: boolean; last_seen_at: string | null }
export interface Batch { release_version?: string; installation_count?: number; targets?: InstallationSummary[]; manual?: boolean; id: string; release_id: string; state: BatchState; max_concurrency: number; fail_pause_after: number; counts: Record<TaskState, number>; created_at: string; finished_at: string | null }
export interface Task { target_version?: string | null; installation?: InstallationSummary; id: string; batch_id: string; installation_id: string; state: TaskState; last_phase: TaskState | null; code: string | null; message: string | null; attempt_id: string | null; lease_expires_at: string | null; created_at: string; finished_at: string | null }
export interface UpdateEvent { id: string; task_id: string; attempt_id: string; seq: number; source: string; payload: unknown; received_at: string }
export interface Preview { eligible_ids: string[]; excluded: { installation_id: string; code: string }[]; affected_installation_count: number }
export interface BatchInput { release_id: string; installation_ids: string[]; max_concurrency: number; fail_pause_after: number }
export interface Enrollment { enrollment_id: string; enrollment_secret?: string; expires_at: string }
export interface Coverage { status: 'registered' | 'bootstrap_required'; installation_ids: string[]; reason: string | null }