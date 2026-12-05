// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

// Epoch-millisecond values from TShark's EK `timestamp` are rendered in the
// browser's local timezone as YYYY-MM-DD HH:mm:ss.SSS (24-hour, zero-padded).
// Anything else (for example the text form of `frame.time`) is returned
// unchanged, so an unparseable value is never blanked or replaced by a date.
function pad(value, width = 2) {
  return String(value).padStart(width, '0')
}

export function formatPacketTime(value) {
  if (typeof value !== 'number' && typeof value !== 'string') return value
  const text = String(value).trim()
  if (!/^-?\d+$/.test(text)) return value

  const milliseconds = Number(text)
  if (!Number.isSafeInteger(milliseconds)) return value
  const date = new Date(milliseconds)
  if (Number.isNaN(date.getTime())) return value

  const year = pad(date.getFullYear(), 4)
  const month = pad(date.getMonth() + 1)
  const day = pad(date.getDate())
  const hours = pad(date.getHours())
  const minutes = pad(date.getMinutes())
  const seconds = pad(date.getSeconds())
  const millis = pad(date.getMilliseconds(), 3)
  return `${year}-${month}-${day} ${hours}:${minutes}:${seconds}.${millis}`
}
