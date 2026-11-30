import axios from 'axios'
import { adminClient } from './client'
import type { ApiResponse } from '@/types/api'
import type { AdminAppRelease, AppReleasePage, AppReleaseSettings, CreateAppReleaseInput, UpdateAppReleaseInput, AppArtifactAbi } from '@/types/appReleases'

export class AppReleaseError extends Error {
  status: number
  data?: unknown
  constructor(status: number, message: string, data?: unknown) {
    super(message)
    this.status = status
    this.data = data
    this.name = 'AppReleaseError'
  }
}

async function request<T>(config: Parameters<typeof adminClient.request>[0]): Promise<T> {
  try {
    const response = await adminClient.request<ApiResponse<T>>({
      ...config,
      validateStatus: (status) => (status >= 200 && status < 300) || status === 409,
    })
    const body = response.data
    if (response.status === 409) throw new AppReleaseError(409, body.message || '版本已被其他管理员修改，请刷新后重试', body)
    if (response.status < 200 || response.status >= 300) throw new AppReleaseError(response.status, body.message || '应用版本请求失败', body)
    if (body.status !== 'success' || body.data == null) throw new AppReleaseError(response.status, body.message || '应用版本响应格式无效', body)
    return body.data
  } catch (error) {
    if (error instanceof AppReleaseError) throw error
    if (axios.isAxiosError(error)) throw new AppReleaseError(error.response?.status || 0, error.message, error.response?.data)
    throw error
  }
}

const root = '/app/releases'
export const appReleases = {
  list: (page: number, pageSize = 20, signal?: AbortSignal) => request<AppReleasePage>({ method: 'GET', url: root, params: { page, pageSize }, signal }),
  create: (input: CreateAppReleaseInput) => request<AdminAppRelease>({ method: 'POST', url: root, data: input }),
  update: (id: string, input: UpdateAppReleaseInput) => request<AdminAppRelease>({ method: 'PATCH', url: root + '/' + encodeURIComponent(id), data: input }),
  uploadArtifact: (id: string, file: File, abi: AppArtifactAbi, revision: number) => {
    const form = new FormData()
    form.append('file', file)
    form.append('abi', abi)
    form.append('revision', String(revision))
    return request<AdminAppRelease>({ method: 'POST', url: root + '/' + encodeURIComponent(id) + '/artifacts', data: form, headers: { 'Content-Type': 'multipart/form-data' }, timeout: 120000 })
  },
  verify: (id: string, revision: number) => request<AdminAppRelease>({ method: 'POST', url: root + '/' + encodeURIComponent(id) + '/verify', data: { revision } }),
  action: (id: string, action: 'publish' | 'pause' | 'revoke', revision: number) => request<AdminAppRelease>({ method: 'POST', url: root + '/' + encodeURIComponent(id) + '/' + action, data: { revision } }),
  settings: () => request<AppReleaseSettings>({ method: 'GET', url: '/app/update/settings' }),
}
