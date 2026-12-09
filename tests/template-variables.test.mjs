import assert from 'node:assert/strict'
import test from 'node:test'
import { extractTemplateVariables, renderTemplateBody, templateButtonParameterLabel } from '../resources/js/lib/whatsappPayloads.js'

test('positional parameters retain their numeric indices', () => {
  assert.deepEqual(extractTemplateVariables('{{2}} after {{1}} and {{2}}'), [1, 2])
  assert.equal(renderTemplateBody('{{2}} after {{1}}', ['first', 'second']), 'second after first')
})

test('named parameters use their first occurrence for arrays and scope keys for objects', () => {
  const body = 'Hello {{student_name}}, your {{course}} class is ready, {{student_name}}.'
  assert.deepEqual(extractTemplateVariables(body), ['student_name', 'course'])
  assert.equal(renderTemplateBody(body, ['Aditi', 'Math']), 'Hello Aditi, your Math class is ready, Aditi.')
  assert.equal(renderTemplateBody(body, { course: 'Math', student_name: 'Aditi' }), 'Hello Aditi, your Math class is ready, Aditi.')
  assert.equal(renderTemplateBody('Welcome {{store}}', ['']), 'Welcome {{store}}')
})

test('dynamic URL and coupon inputs retain their button positions', () => {
  assert.equal(templateButtonParameterLabel({ type: 'URL', url: 'https://example.test/{{1}}' }, 2), 'URL suffix 3')
  assert.equal(templateButtonParameterLabel({ type: 'COPY_CODE' }, 3), 'Coupon code 4')
  assert.equal(templateButtonParameterLabel({ type: 'URL', url: 'https://www.whatsapp.com/otp/code/?otp={{1}}' }, 0, { category: 'AUTHENTICATION' }), '')
})
