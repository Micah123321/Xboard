export type AppReleaseChannel = 'stable' | 'preview'
export type AppReleaseStatus = 'draft' | 'verified' | 'published' | 'paused' | 'revoked'
export type AppArtifactAbi = 'universal' | 'arm64-v8a' | 'armeabi-v7a' | 'x86' | 'x86_64'

export interface AppArtifact {
  id: string
  abi: AppArtifactAbi
  url: string
  sha256: string
  size: number
  minSdk: number
  targetSdk: number
  signerSha256: string
}

export interface AdminAppRelease {
  id: string
  packageName: string
  versionName: string
  versionCode: number
  channel: AppReleaseChannel
  notes: string
  status: AppReleaseStatus
  publishedAt: number | null
  minSupportedVersionCode: number
  forceUpdate: boolean
  mandatoryAfter: number
  rolloutPercent: number
  artifacts: AppArtifact[]
  revision: number
  createdAt: number
  verificationError: string | null
  metrics?: {
    downloaded: number
    install_started: number
    install_succeeded: number
    install_failed: number
    cancelled: number
  }
}

export interface AppReleasePage {
  items: AdminAppRelease[]
  total: number
  page: number
  pageSize: number
}

export interface CreateAppReleaseInput {
  versionName: string
  versionCode: number
  channel: AppReleaseChannel
  notes: string
  minSupportedVersionCode: number
  forceUpdate: boolean
  mandatoryAfter: number
  rolloutPercent: number
}

export interface UpdateAppReleaseInput {
  revision: number
  notes?: string
  minSupportedVersionCode?: number
  forceUpdate?: boolean
  mandatoryAfter?: number
  rolloutPercent?: number
}

export interface AppReleaseSettings {
  packageName: string
  signerSha256: string
  keyId: string
  publicKeyBase64: string
  signingConfigured: boolean
  verifierConfigured: boolean
  feedUrl: string
}
