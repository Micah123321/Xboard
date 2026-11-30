import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import assert from 'node:assert/strict'
import vm from 'node:vm'
import ts from 'typescript'
import { reactive, ref, computed } from 'vue'

// Execute the actual setup logic with mocked transport and UI, without a DOM dependency.
const source = readFileSync(new URL('./AppUpdatesView.vue', import.meta.url), 'utf8').split('<script setup lang="ts">')[1].split('</script>')[0].replace(/^import .*$/gm, '')
function setup(overrides = {}) {
  const messages = []
  const appReleases = { list: async () => ({ items: [], total: 0 }), settings: async () => ({}), ...overrides }
  class AppReleaseError extends Error { constructor(status) { super('conflict'); this.status = status } }
  const code = ts.transpileModule(source + '\n;globalThis.result = { validateForm, canPublish, canVerify, verify, actionLabel, friendlyError, form, editing, files, dialogOpen, saveRelease, uploadFiles, releases };', { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.None } }).outputText
  const context = vm.createContext({ reactive, ref, computed, onMounted: () => {}, appReleases, AppReleaseError, ElMessage: { warning: m => messages.push(m), success: m => messages.push(m), error: m => messages.push(m) }, ElMessageBox: { confirm: async () => {} } })
  vm.runInContext(code, context)
  return { ...context.result, AppReleaseError, messages }
}
const valid = { versionName: '1.2', versionCode: 2, channel: 'stable', notes: '', minSupportedVersionCode: 0, forceUpdate: false, mandatoryAfter: 0, rolloutPercent: 100 }
test('validates fields and rejects invalid numeric and channel boundaries', () => {
  const s = setup()
  assert.equal(s.validateForm(valid), '')
  for (const patch of [{ versionName: ' ' }, { versionCode: 0 }, { versionCode: 1.5 }, { channel: 'beta' }, { minSupportedVersionCode: -1 }, { minSupportedVersionCode: 3 }, { mandatoryAfter: NaN }, { rolloutPercent: 101 }, { rolloutPercent: -1 }]) assert.notEqual(s.validateForm({ ...valid, ...patch }), '')
  assert.equal(s.validateForm({ ...valid, channel: 'preview', rolloutPercent: 0 }), '')
})
test('publish requires verified state and an artifact', () => {
  const s = setup()
  for (const status of ['draft', 'published', 'revoked']) assert.equal(s.canPublish({ status, artifacts: [{}] }), false)
  assert.equal(s.canPublish({ status: 'verified', artifacts: [] }), false)
  assert.equal(s.canPublish({ status: 'verified', artifacts: [{}] }), true)
  assert.equal(s.canPublish({ status: 'paused', artifacts: [{}] }), true)
  assert.equal(s.canPublish({ status: 'paused', artifacts: [] }), false)
  assert.equal(s.actionLabel('publish', 'paused'), '恢复发布')
})
test('revision conflict refreshes list and closes stale policy editor without retry', async () => {
  let calls = 0, refreshes = 0
  let s
  s = setup({ update: async () => { calls++; throw new s.AppReleaseError(409) }, list: async () => { refreshes++; return { items: [{ id: 'new', revision: 4 }], total: 1 } } })
  Object.assign(s.form, valid)
  s.editing.value = { id: 'old', revision: 3 }
  s.dialogOpen.value = true
  await s.saveRelease()
  await new Promise(resolve => setImmediate(resolve))
  assert.equal(calls, 1); assert.equal(refreshes, 1)
  assert.equal(s.dialogOpen.value, false)
  assert.equal(s.releases.value[0].revision, 4)
})
test('multi ABI uploads use returned revisions and retain successful progress after failure', async () => {
  const revisions = []
  const s = setup({ uploadArtifact: async (id, file, abi, revision) => { revisions.push(revision); if (abi === 'arm64-v8a') throw new Error('upload failed'); return { id, revision: revision + 1, status: 'draft' } } })
  s.files.universal = { name: 'universal.apk' }; s.files['arm64-v8a'] = { name: 'arm.apk' }
  await s.uploadFiles({ id: 'release', revision: 7, status: 'draft' })
  assert.deepEqual(revisions, [7, 8]); assert.equal(s.editing.value.revision, 8)
  assert.equal(s.files.universal, null); assert.equal(s.files['arm64-v8a'].name, 'arm.apk')
})
test('verification only permits draft and verified states', async () => {
  let calls = 0
  const s = setup({ verify: async () => { calls++ } })
  for (const status of ['paused', 'published', 'revoked']) {
    assert.equal(s.canVerify({ status }), false)
    await s.verify({ status, id: 'release', revision: 1 })
  }
  assert.equal(calls, 0)
  for (const status of ['draft', 'verified']) {
    assert.equal(s.canVerify({ status }), true)
    await s.verify({ status, id: 'release', revision: 1 })
  }
  assert.equal(calls, 2)
})
test('maps backend errors to actionable Chinese messages', () => {
  const s = setup()
  assert.match(s.friendlyError('app_update_version_exists'), /版本号已存在/)
  assert.match(s.friendlyError('app_update_apk_packageName_mismatch'), /不一致/)
  assert.match(s.friendlyError('app_update_apk_tools_not_configured'), /尚未配置/)
  assert.match(s.friendlyError('Network Error'), /网络/)
  assert.match(s.friendlyError('app_update_unknown'), /操作失败/)
})
