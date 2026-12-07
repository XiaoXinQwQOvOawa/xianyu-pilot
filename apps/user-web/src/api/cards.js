import request from '../utils/request.js'
import { pageParams } from '../utils/apiData.js'

// ─── 卡密分组 ───
export function getCards(params = {}) {
  return request({ url: '/cards', method: 'get', params: pageParams(params) })
}

export function createCard(data) {
  return request({ url: '/cards', method: 'post', data })
}

export function updateCard(id, data) {
  return request({ url: `/cards/${id}`, method: 'put', data })
}

export function deleteCard(id) {
  return request({ url: `/cards/${id}`, method: 'delete' })
}

// ─── 卡密明细 ───
export function getCardItems(groupId, params = {}) {
  return request({ url: `/cards/${groupId}/items`, method: 'get', params: pageParams(params) })
}

export function createCardItem(groupId, data) {
  return request({ url: `/cards/${groupId}/items`, method: 'post', data })
}

export function batchCreateCardItems(groupId, data) {
  return request({ url: `/cards/${groupId}/items/batch`, method: 'post', data })
}

export function deleteCardItem(groupId, itemId) {
  return request({ url: `/cards/${groupId}/items/${itemId}`, method: 'delete' })
}

export function resetCardItem(groupId, itemId) {
  return request({ url: `/cards/${groupId}/items/${itemId}/reset`, method: 'post' })
}

export function markCardItemInvalid(groupId, itemId) {
  return request({ url: `/cards/${groupId}/items/${itemId}/invalid`, method: 'post' })
}

export function lockCardItem(groupId, itemId) {
  return request({ url: `/cards/${groupId}/items/${itemId}/lock`, method: 'post' })
}

// ─── 库存统计 ───
export function getCardStockStats(groupId) {
  return request({ url: `/cards/${groupId}/stats`, method: 'get' })
}

export function getCardGroupDetail(groupId) {
  return request({ url: `/cards/${groupId}`, method: 'get' })
}

// ─── 使用记录 ───
export function getCardUsageRecords(groupId, params = {}) {
  return request({ url: `/cards/${groupId}/usage`, method: 'get', params: pageParams(params) })
}

// ─── 导出 ───
export function exportCardItems(groupId, params = {}) {
  return request({ url: `/cards/${groupId}/export`, method: 'get', params, responseType: 'blob' })
}

// ─── 导入验证 ───
export function validateCardImport(data) {
  return request({ url: '/cards/import/validate', method: 'post', data })
}

// ─── 库存预警 ───
export function getCardAlerts() {
  return request({ url: '/cards/alerts', method: 'get' })
}

// ─── ACG-Faka 发卡网外部货源 ───
// 后端由 Java 网关透传到 Python /api/acg-faka/*；私钥只保存在服务端，不会回传。
export function getAcgFakaSource(groupId) {
  return request({ url: '/acg-faka/source/get', method: 'post', data: { groupId } })
}

export function saveAcgFakaSource(data) {
  return request({ url: '/acg-faka/source/save', method: 'post', data })
}

export function deleteAcgFakaSource(groupId) {
  return request({ url: '/acg-faka/source/delete', method: 'post', data: { groupId } })
}

export function testAcgFakaSource(groupId) {
  return request({ url: '/acg-faka/test', method: 'post', data: { groupId } })
}

export function syncAcgFakaStock(groupId) {
  return request({ url: '/acg-faka/stock', method: 'post', data: { groupId } })
}

export function getAcgFakaCommodities(groupId) {
  return request({ url: '/acg-faka/commodities', method: 'post', data: { groupId } })
}
