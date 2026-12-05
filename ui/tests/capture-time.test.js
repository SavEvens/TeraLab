// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

import { describe, expect, it } from 'vitest'
import { formatPacketTime } from '../src/captures/time'

describe('packet time formatting', () => {
  it('formats a known epoch-millisecond string with zero-padded fields in local time', () => {
    // Local components keep the expectation valid in UTC and in any other TZ.
    const epoch = new Date(2026, 0, 2, 3, 4, 5, 6).getTime()
    expect(typeof String(epoch)).toBe('string')
    expect(formatPacketTime(String(epoch))).toBe('2026-01-02 03:04:05.006')
  })

  it('formats a numeric epoch-millisecond value with three-digit milliseconds', () => {
    const epoch = new Date(2026, 11, 4, 21, 41, 41, 54).getTime()
    expect(typeof epoch).toBe('number')
    expect(formatPacketTime(epoch)).toBe('2026-12-04 21:41:41.054')
  })

  it('formats a signed epoch before 1970', () => {
    const epoch = new Date(1969, 11, 31, 23, 59, 59, 999).getTime()
    expect(formatPacketTime(epoch)).toBe('1969-12-31 23:59:59.999')
  })

  it('returns empty, non-numeric, unparseable and non-string values unchanged', () => {
    const fallbacks = [
      '',
      '   ',
      '12:00:00',
      'not a date',
      '1796390101054abc',
      '1.5',
      '999999999999999999999',
      '<img src=x onerror=alert(1)>',
      null,
      undefined
    ]
    for (const value of fallbacks) expect(formatPacketTime(value)).toBe(value)
  })
})
