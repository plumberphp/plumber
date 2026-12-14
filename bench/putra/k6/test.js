// Anton Putra's ramp (lesson 275, Tester.toml): from 1 to MAX_CLIENTS clients, one more stage every STAGE seconds,
// each client sending a request, waiting 40 ms, and giving up on an answer after 1 s. The point is where each
// framework starts to fail, not one number at a fixed load.
import http from 'k6/http'
import { check, sleep } from 'k6'

const test = __ENV.TEST ?? 'get'                     // get: GET /api/users; post: POST /api/users (Postgres)
const maxClients = Number(__ENV.MAX_CLIENTS ?? 1000)
const stage = `${__ENV.STAGE_S ?? 15}s`
const steps = Number(__ENV.STEPS ?? 20)
const url = `${__ENV.TARGET ?? 'http://app:8080'}/api/users`

export const options = {
  discardResponseBodies: true,
  scenarios: {
    ramp: {
      executor: 'ramping-vus',
      startVUs: 1,
      stages: Array.from({ length: steps }, (_, i) => ({ duration: stage, target: Math.round(maxClients * (i + 1) / steps) })),
      gracefulRampDown: '0s',
    },
  },
}

const body = () => JSON.stringify({ name: 'Ada Lovelace', address: '12 St James\'s Square', phone: '020-7946-0018' })
const params = { timeout: '1s', headers: { 'Content-Type': 'application/json' }, tags: { test } }

export default function () {
  const res = test === 'post' ? http.post(url, body(), params) : http.get(url, params)
  check(res, { ok: r => r.status === (test === 'post' ? 201 : 200) })
  sleep(0.04)
}
