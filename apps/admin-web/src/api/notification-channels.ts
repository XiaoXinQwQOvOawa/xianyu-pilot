import request from '@/utils/http'
import { requireListPayload, requireRecordPayload } from '@/utils/api-payload'

export interface NotificationChannelDefault {
  id: number
  channelKey: string
  channelType: string
  name: string
  enabled: number
  webhookUrl?: string
  template?: string
  timeoutSeconds?: number
  retryCount?: number
  secretConfigured?: boolean
  receiverConfigured?: boolean
  updatedTime?: string
}

export function fetchNotificationChannels() {
  return request.get<any>({ url: '/notification-channels' })
    .then(value => requireListPayload<NotificationChannelDefault>(value, '通知渠道'))
}

export function saveNotificationChannel(data: Record<string, any>) {
  return request.post<any>({ url: '/notification-channels', data, showSuccessMessage: true })
    .then(value => requireRecordPayload<Record<string, any>>(value, '通知渠道'))
}

export function setNotificationChannelEnabled(id: number, enabled: number) {
  return request.put<void>({
    url: `/notification-channels/${id}/enabled`,
    params: { enabled },
    showSuccessMessage: true
  })
}

export function deleteNotificationChannel(id: number) {
  return request.del<void>({ url: `/notification-channels/${id}`, showSuccessMessage: true })
}