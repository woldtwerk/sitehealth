import { describe, expect, it } from 'vitest'
import { loadConfig } from '../src/config.ts'

describe('environment configuration', () => {
  it('treats empty and blank numeric variables as unset', () => {
    expect(loadConfig({ WORKER_HOST_DELAY_MS: '' }).hostDelayMs).toBe(500)
    expect(loadConfig({ WORKER_HOST_DELAY_MS: '   ' }).hostDelayMs).toBe(500)
    expect(loadConfig({ WORKER_HOST_CONCURRENCY: '' }).hostConcurrency).toBe(2)
  })

  it('keeps explicit values, including a zero delay', () => {
    expect(loadConfig({ WORKER_HOST_DELAY_MS: '0' }).hostDelayMs).toBe(0)
    expect(loadConfig({ WORKER_HOST_DELAY_MS: '25' }).hostDelayMs).toBe(25)
    expect(loadConfig({ WORKER_HOST_CONCURRENCY: '3' }).hostConcurrency).toBe(3)
  })
})
