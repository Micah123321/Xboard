import { adminClient } from './client'
import type { AdminNodeEntryPoint, ApiResponse } from '@/types/api'

export interface EntryConfig {
  host: string
  entry_points: AdminNodeEntryPoint[] | null
  entry_points_enabled: boolean
}
export interface EntryNode extends EntryConfig { id: number; name: string; port: number | string; parent_id: number }
export interface EntryRule { id: number; name: string; tunnel_id: number; tunnel_name: string; port: number; hosts: string[]; status: 0 | 1 }
export interface Binding { server_id: number; forward_id: number }
interface BindRequest { name: string; tunnel_id: number; bindings: Binding[] }
export interface EntryGroup extends BindRequest { id: number }
export interface EntryHistory { id: number; group_id: number; created_at: number; rolled_back: boolean }
export interface EntryState { configured: boolean; nodes: EntryNode[]; groups: EntryGroup[]; history: EntryHistory[] }
export type EntryMode = 'preserve' | 'only' | 'random'
export interface EntryPolicy { group_id: number; primary: string; extras: string[]; mode: EntryMode }
export interface EntryPreview {
  rows: { server_id: number; name: string; port: number; before: EntryConfig; after: EntryConfig }[]
  conflicts: string[]
  token: string
}

const root = '/flux-entry'
function unwrap<T>(body: ApiResponse<T>) {
  if (body.status && body.status !== 'success') throw new Error(body.message || '入口操作失败')
  return body.data
}
async function post<T>(path: string, payload?: unknown) {
  return unwrap((await adminClient.post<ApiResponse<T>>(root + path, payload, { timeout: 150000 })).data)
}
export const getEntryState = async () => unwrap((await adminClient.get<ApiResponse<EntryState>>(root + '/state')).data)
export const refreshEntryRules = () => post<{ rules: EntryRule[] }>('/refresh')
export const bindEntry = (request: BindRequest) => post<EntryGroup>('/bind', request)
export const unbindEntry = (group_id: number) => post('/unbind', { group_id })
export const previewEntry = (policy: EntryPolicy) => post<EntryPreview>('/preview', policy)
export const publishEntry = (policy: EntryPolicy, token: string) => post('/publish', { ...policy, token })
export const rollbackEntry = (batch_id: number) => post('/rollback', { batch_id })

export interface FluxConnectionInfo { url: string | null; token_present: boolean; configured: boolean }
export interface FluxConnectionTest { rule_count: number; checked_at: string }
export const getFluxConnection = async () => unwrap((await adminClient.get<ApiResponse<FluxConnectionInfo>>(root + '/connection')).data)
export const testFluxConnection = () => post<FluxConnectionTest>('/connection/test')
