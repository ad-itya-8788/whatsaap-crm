// Ye Node.js demo bearer key check karta hai aur optional test enquiry bhejta hai.
// Node.js 20+. Set PING_API_BASE_URL and PING_API_KEY in your server environment.
// node ping-api-demo.mjs
// node ping-api-demo.mjs --types
// node ping-api-demo.mjs --send-enquiry enquiry.json
// Copy the request JSON from Settings > API Keys > Integration Guide.
// Use a test number you control. Reuse enquiry_id when retrying the same enquiry.

import { readFile } from 'node:fs/promises'
import { pathToFileURL } from 'node:url'

// Server se API call karke response status aur body return karta hai.
export async function pingRequest(path, payload) {
  const base = process.env.PING_API_BASE_URL
  const key = process.env.PING_API_KEY
  if (!base || !key) throw new Error('Set PING_API_BASE_URL and PING_API_KEY first.')

  const origin = new URL(base)
  const local = ['localhost', '127.0.0.1', '[::1]'].includes(origin.hostname)
  if ((!local && origin.protocol !== 'https:') || !['http:', 'https:'].includes(origin.protocol)
    || origin.username || origin.password || origin.search || origin.hash) {
    throw new Error('Use an HTTPS CRM base URL. HTTP is supported for local development.')
  }

  const response = await fetch(`${origin.href.replace(/\/+$/, '')}/api/v1/${path}`, {
    method: payload === undefined ? 'GET' : 'POST',
    headers: {
      Authorization: `Bearer ${key}`,
      Accept: 'application/json',
      ...(payload !== undefined && { 'Content-Type': 'application/json' }),
    },
    body: payload === undefined ? undefined : JSON.stringify(payload),
    redirect: 'error',
    signal: AbortSignal.timeout(30_000),
  })
  const body = response.headers.get('content-type')?.includes('application/json')
    ? await response.json()
    : await response.text()
  return { ok: response.ok, status: response.status, body }
}

// Command ke hisaab se authentication, mapping fields ya enquiry send test karta hai.
async function main(args) {
  let result
  if (args.length === 0) {
    result = await pingRequest('me')
  } else if (args.length === 1 && args[0] === '--types') {
    result = await pingRequest('enquiry-types?include=fields')
  } else if (args.length === 2 && args[0] === '--send-enquiry') {
    const payload = JSON.parse(await readFile(args[1], 'utf8'))
    if (!payload?.enquiry_id || !payload?.enquiry_type || !/^\+[1-9]\d{6,14}$/.test(payload?.phone ?? '')) {
      throw new Error('The JSON file must include enquiry_id, enquiry_type and a test phone starting with + and its country code.')
    }
    result = await pingRequest('enquiries', payload)
  } else {
    throw new Error('Usage: node ping-api-demo.mjs [--types | --send-enquiry enquiry.json]')
  }

  console.log(`HTTP ${result.status}`)
  console.log(JSON.stringify(result.body, null, 2))
  if (!result.ok) process.exitCode = 1
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  await main(process.argv.slice(2)).catch((error) => {
    console.error(error.message)
    process.exitCode = 1
  })
}
