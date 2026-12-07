<template>
  <div class="notify-channels-page">
    <ElCard shadow="never" class="panel-card">
      <template #header>
        <div class="card-head">
          <div>
            <strong>全局默认通知渠道</strong>
            <p class="sub">用户没有自行配置任何通知渠道时，通知派发会自动继承这里已启用的渠道；用户一旦配置了自己的渠道，则完全以用户配置为准。</p>
          </div>
          <ElButton :loading="loading" @click="load">刷新</ElButton>
        </div>
      </template>

      <ElAlert type="info" :closable="false" show-icon class="hint">
        邮件渠道请在「通知与风控 → 邮件配置草稿」中配置；这里的邮件渠道不参与全局继承。
      </ElAlert>

      <ElTable v-loading="loading" :data="rows" border stripe>
        <template #empty><div class="empty-state">暂无默认渠道</div></template>
        <ElTableColumn label="渠道" min-width="150">
          <template #default="{ row }">
            <div class="channel-cell">
              <b>{{ row.name }}</b>
              <small class="muted">{{ typeLabel(row.channelType) }}</small>
            </div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="目标" min-width="260" show-overflow-tooltip>
          <template #default="{ row }">
            <span v-if="row.channelType === 'pushplus'">{{ row.receiverConfigured ? '已配置 PushPlus Token' : '未配置 Token' }}</span>
            <span v-else>{{ row.webhookUrl || '未配置 Webhook 地址' }}</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="密钥" width="110">
          <template #default="{ row }">
            <ElTag v-if="row.secretConfigured" type="success" size="small">已配置</ElTag>
            <ElTag v-else type="info" size="small">未配置</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="启用" width="90">
          <template #default="{ row }">
            <ElSwitch
              :model-value="Number(row.enabled) === 1 ? 1 : 0"
              :active-value="1"
              :inactive-value="0"
              :loading="togglingId === row.id"
              @change="(value: number) => onToggle(row, value)"
            />
          </template>
        </ElTableColumn>
        <ElTableColumn label="更新时间" width="170">
          <template #default="{ row }">{{ formatTime(row.updatedTime) }}</template>
        </ElTableColumn>
        <ElTableColumn label="操作" width="100" fixed="right">
          <template #default="{ row }">
            <ElButton link type="primary" @click="openEdit(row)">编辑</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
    </ElCard>

    <ElDialog v-model="dialogVisible" :title="form.id ? '编辑默认渠道' : '默认渠道'" width="580px">
      <ElForm :model="form" label-width="120px">
        <ElFormItem label="名称">
          <ElInput v-model="form.name" maxlength="120" placeholder="渠道名称" />
        </ElFormItem>
        <ElFormItem label="渠道类型">
          <ElTag type="primary">{{ typeLabel(form.channelType) }}</ElTag>
        </ElFormItem>
        <template v-if="form.channelType !== 'pushplus'">
          <ElFormItem label="Webhook 地址" required>
            <ElInput v-model="form.webhookUrl" placeholder="https://..." />
          </ElFormItem>
          <ElFormItem label="签名密钥">
            <ElInput
              v-model="form.secret"
              type="password"
              show-password
              :placeholder="form.secretConfigured ? '已配置，留空保持不变' : '可选，飞书/钉钉机器人签名密钥'"
            />
          </ElFormItem>
        </template>
        <template v-else>
          <ElFormItem label="PushPlus Token" required>
            <ElInput
              v-model="form.receiver"
              type="password"
              show-password
              :placeholder="form.receiverConfigured ? '已配置，留空保持不变' : 'PushPlus 接收 Token'"
            />
          </ElFormItem>
        </template>
        <ElFormItem label="消息模板">
          <ElInput v-model="form.template" type="textarea" :rows="3" placeholder="{title}&#10;{content}" />
        </ElFormItem>
        <ElRow :gutter="12">
          <ElCol :span="12">
            <ElFormItem label="超时（秒）">
              <ElInputNumber v-model="form.timeoutSeconds" :min="1" :max="120" :step="1" style="width: 100%" />
            </ElFormItem>
          </ElCol>
          <ElCol :span="12">
            <ElFormItem label="重试次数">
              <ElInputNumber v-model="form.retryCount" :min="0" :max="10" :step="1" style="width: 100%" />
            </ElFormItem>
          </ElCol>
        </ElRow>
        <ElFormItem label="启用">
          <ElSwitch v-model="form.enabledBool" />
          <span class="form-tip">启用后，未配置渠道的用户会自动收到该渠道的通知。</span>
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="dialogVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" @click="submit">保存</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<script setup lang="ts">
  import { onMounted, reactive, ref } from 'vue'
  import { ElMessage } from 'element-plus'
  import {
    fetchNotificationChannels,
    saveNotificationChannel,
    setNotificationChannelEnabled,
    type NotificationChannelDefault
  } from '@/api/notification-channels'

  defineOptions({ name: 'AdminNotifyChannelsPage' })

  const loading = ref(false)
  const saving = ref(false)
  const togglingId = ref<number | null>(null)
  const rows = ref<NotificationChannelDefault[]>([])
  const dialogVisible = ref(false)

  const form = reactive<any>({
    id: 0,
    name: '',
    channelType: 'webhook',
    webhookUrl: '',
    secret: '',
    receiver: '',
    secretConfigured: false,
    receiverConfigured: false,
    template: '{title}\n{content}',
    timeoutSeconds: 10,
    retryCount: 3,
    enabledBool: false
  })

  const TYPE_LABELS: Record<string, string> = {
    webhook: '通用 Webhook',
    feishu: '飞书机器人',
    dingtalk: '钉钉机器人',
    wechat_work: '企业微信群机器人',
    pushplus: 'PushPlus'
  }

  function typeLabel(type?: string) {
    return TYPE_LABELS[type || ''] || type || '-'
  }

  function formatTime(value?: string) {
    if (!value) return '—'
    const date = new Date(value)
    if (Number.isNaN(date.getTime())) return String(value)
    return date.toLocaleString('zh-CN', { hour12: false })
  }

  async function load() {
    loading.value = true
    try {
      rows.value = await fetchNotificationChannels()
    } catch (error: any) {
      ElMessage.error(error?.message || '通知渠道读取失败')
    } finally {
      loading.value = false
    }
  }

  function openEdit(row: NotificationChannelDefault) {
    form.id = row.id
    form.name = row.name
    form.channelType = row.channelType
    form.webhookUrl = row.webhookUrl || ''
    form.secret = ''
    form.receiver = ''
    form.secretConfigured = Boolean(row.secretConfigured)
    form.receiverConfigured = Boolean(row.receiverConfigured)
    form.template = row.template || '{title}\n{content}'
    form.timeoutSeconds = Number(row.timeoutSeconds) || 10
    form.retryCount = Number(row.retryCount) || 0
    form.enabledBool = Number(row.enabled) === 1
    dialogVisible.value = true
  }

  async function submit() {
    saving.value = true
    try {
      await saveNotificationChannel({
        id: form.id || undefined,
        name: form.name,
        channelType: form.channelType,
        webhookUrl: form.webhookUrl,
        secret: form.secret,
        receiver: form.receiver,
        template: form.template,
        timeoutSeconds: form.timeoutSeconds,
        retryCount: form.retryCount,
        enabled: form.enabledBool ? 1 : 0
      })
      dialogVisible.value = false
      await load()
    } catch (error: any) {
      ElMessage.error(error?.message || '保存失败')
    } finally {
      saving.value = false
    }
  }

  async function onToggle(row: NotificationChannelDefault, value: number) {
    togglingId.value = row.id
    try {
      await setNotificationChannelEnabled(row.id, value)
      row.enabled = value
      ElMessage.success(value === 1 ? '已启用' : '已停用')
    } catch (error: any) {
      ElMessage.error(error?.message || '操作失败')
      await load()
    } finally {
      togglingId.value = null
    }
  }

  onMounted(load)
</script>

<style scoped lang="scss">
  .notify-channels-page {
    display: flex;
    flex-direction: column;
    gap: 16px;
  }
  .card-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 16px;
    strong {
      font-size: 16px;
    }
    .sub {
      margin: 6px 0 0;
      font-size: 12px;
      color: #6b7280;
      line-height: 1.6;
    }
  }
  .hint {
    margin: 0 0 16px;
  }
  .channel-cell {
    display: flex;
    flex-direction: column;
    gap: 2px;
  }
  .muted {
    color: #9ca3af;
    font-size: 12px;
  }
  .empty-state {
    text-align: center;
    color: #9ca3af;
    padding: 24px;
  }
  .form-tip {
    margin-left: 12px;
    color: #9ca3af;
    font-size: 12px;
  }
</style>