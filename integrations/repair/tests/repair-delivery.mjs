// node repair-delivery.mjs [mutation]. All roles, sales, inquiries, Vault, HTTP and cron live in memory.
import {readFileSync} from 'node:fs'
import assert from 'node:assert/strict'
import {PGlite} from '@electric-sql/pglite'

const db = new PGlite()
const run = sql => db.exec(sql)
const rows = async (sql, params=[]) => (await db.query(sql, params)).rows
const one = async (sql, params) => (await rows(sql, params))[0]
const denied = async sql => assert.rejects(() => run(sql), e => e.code === '42501', sql)
const owner = '10000000-0000-4000-8000-000000000001'
const other = '10000000-0000-4000-8000-000000000002'
const token = 'c'.repeat(64)
const chat = 'https://chat.googleapis.com/v1/spaces/FAKE-space/messages?key=TEST&token=test_only-0'
const endpoint = 'https://torudake-app.com/api/intake/repair'
const table = 'kenki_private.repair_delivery'
const dispatch = () => run('select kenki_private.dispatch_repair_delivery()')
const send = async p => (await one('select public.kenki_contact($1::jsonb) as saved', [JSON.stringify(p)])).saved
const pending = async () => rows('select * from '+table+' order by request_key')
const state = async () => (await pending())[0]
const calls = () => rows('select * from mock.calls order by serial')
const due = () => run('update '+table+" set next_attempt_at=now()-interval '1 second' where notified_at is null")
const request = {topic:'repair', consent:true, request_key:crypto.randomUUID(), company:'FixtureCorp',
  email:'guest@example.invalid', name:'FixtureName', message:'FixtureBody 990000円', quote:null}
const source = name => readFileSync(new URL('../supabase/migrations/'+name,import.meta.url),'utf8')
const fixture = readFileSync(new URL('./fixtures/20261217_kenki_quote.sql',import.meta.url),'utf8')
// The in-memory transport only accepts the fixture space. Exercise the same pin check.
const original = source('20261221102642_kenki_repair_delivery.sql')
  .replace('ef6f54ef217b358a16d5a7b35ef46229bed4020e47ad0dde623b7e8e148b3f77', '93aa9cb94edb307b6c2d83c341827ecba593a257282a8c84e29406b648f5dcb8')
const mutations = {
  intakeOwner: ["and prosecdef and pg_get_userbyid(proowner)='postgres'", "and prosecdef"],
  intakeDefiner: ["and prosecdef and pg_get_userbyid(proowner)='postgres'", "and pg_get_userbyid(proowner)='postgres'"],
  httpGrant: ["has_schema_privilege(role_name, 'kenki_transport', 'USAGE')","false"],
  vaultGrant: ["has_table_privilege(role_name, 'vault.decrypted_secrets', 'SELECT')","false"],
  rls: ['enable row level security','disable row level security'],
  tableGrant: ['revoke all on kenki_private.repair_delivery from public, anon, authenticated, service_role;',''],
  triggerGrant: ['revoke all on function kenki_private.enqueue_repair_delivery() from public, anon, authenticated, service_role;',''],
  workerGrant: ['revoke all on function kenki_private.dispatch_repair_delivery() from public, anon, authenticated, service_role;',''],
  workerRole: ["if current_user <> 'postgres' then", 'if false then'],
  enqueueConsent: ['new.consent is true and exists', 'exists'],
  enqueueOwner: ['and r.owner_id = new.owner_id', ''],
  sendConsent: ['i.consent is true and d.notified_at', 'd.notified_at'],
  sendOwner: ['and r.owner_id = i.owner_id', ''],
  sourceKey: ["'event_id', item.event_id", "'event_id', (select request_key from kenki_private.repair_delivery limit 1)"],
  accepted: ['not chat and result = 204', 'not chat and result in (200, 204)'],
  chatSuccess: ['chat and result = 200 then', 'chat and result in (200, 429) then'],
  keyShape: ["credential !~ '^[a-f0-9]{64}$'", 'false'],
  destination: ['^https://chat[.]googleapis[.]com/', '^https://[^/]+/'],
  otherSpace: ["or encode(sha256(convert_to(split_part(credential, '/', 6), 'UTF8')), 'hex') <> '93aa9cb94edb307b6c2d83c341827ecba593a257282a8c84e29406b648f5dcb8'", ''],
  due: ['and d.next_attempt_at <= now()', ''],
  chatId: ['target := credential;', "target := credential || '&requestId=' || item.event_id::text;"],
}
const linkMutations = {
  linkRole: ["if current_user <> 'postgres' then", 'if false then'],
  linkOwner: ["and pg_catalog.pg_get_userbyid(p.proowner) = 'postgres'", ''],
  linkInvoker: ['and not p.prosecdef', ''],
  linkMarker: ['cardinality(string_to_array(definition, old_notice)) <> 2', 'false'],
  linkPath: ['https://torudake-app.com/repairs/waiting', 'https://torudake-app.com/dashboard'],
}
const issue = process.argv[2]
if (issue) assert.ok(Object.hasOwn(mutations, issue) || Object.hasOwn(linkMutations, issue))
function mutate(sql, guards) {
  if (!Object.hasOwn(guards, issue)) return sql
  const changed = sql.replace(...guards[issue])
  assert.notEqual(changed,sql,'mutation must change a guard')
  return changed
}
const migration = mutate(original, mutations)
const waitingLink = mutate(source('20261221123259_kenki_repair_waiting_link.sql'), linkMutations)

async function install() {
  await run(`
    create role anon; create role authenticated; create role service_role bypassrls;
    create schema auth;
    create function auth.uid() returns uuid language sql stable as $$
      select nullif(current_setting('request.jwt.claim.sub',true),'')::uuid
    $$;
    grant usage on schema auth to authenticated;
    create table public.estimates(user_id uuid,total_with_tax int,title text,work_description text,status text,
      short_work_option_id int,pricing_mode text,estimate_date date,valid_until date);
    insert into public.estimates (user_id) select '${owner}' from generate_series(1,8);
  `)
  await run(fixture)
  await run(`
    grant usage on schema kenki_private to service_role;
    alter default privileges in schema kenki_private grant all on tables to anon, authenticated, service_role;
    create schema vault;
    create table vault.decrypted_secrets(name text primary key, decrypted_secret text);
    grant select on vault.decrypted_secrets to service_role;
    insert into vault.decrypted_secrets values ('kenki_repair_torudake_v1','${token}'),('kenki_repair_chat_v1','${chat}');
    create schema mock;
    create table mock.calls(serial serial, url text, token text, payload jsonb, headers integer);
    create table mock.codes(task integer, chat integer);
    insert into mock.codes values (204, 200);
    create schema kenki_transport;
    grant usage on schema kenki_transport to anon,authenticated,service_role;
    create type kenki_transport.http_method as enum ('POST','GET');
    create type kenki_transport.http_header as (field varchar, value varchar);
    create type kenki_transport.http_request as (method kenki_transport.http_method, uri varchar,
      headers kenki_transport.http_header[], content_type varchar, content varchar);
    create type kenki_transport.http_response as (status integer, content_type varchar, headers kenki_transport.http_header[], content varchar);
    create function kenki_transport.http(req kenki_transport.http_request) returns kenki_transport.http_response language plpgsql as $$
    declare code integer;
    begin
      if req.method <> 'POST' or req.content_type <> 'application/json' then raise exception 'bad request'; end if;
      insert into mock.calls(url, token, payload, headers)
      values (req.uri,(select value from unnest(req.headers) where field='Authorization'),
              req.content::jsonb,cardinality(req.headers));
      select case when req.uri='${endpoint}' then task else chat end into code from mock.codes;
      if code=-1 then raise exception 'private error %', req.uri; end if;
      return row(code,'application/json',null,'private reply')::kenki_transport.http_response;
    end $$;
    create schema cron;
    create table cron.schedule_fixture(jobname text, schedule text, command text);
    create function cron.schedule(text,text,text) returns bigint language sql as $$
       insert into cron.schedule_fixture values ($1,$2,$3); select 1::bigint;
    $$;
  `)
  await run('set role anon')
  const old = {...request,request_key:crypto.randomUUID()}
  assert.equal((await send(old)).ok,true)
  await run('reset role')
  await assert.rejects(() => run(migration), /Check the delivery worker/, 'public HTTP must block installation')
  await run('rollback; revoke usage on schema kenki_transport from anon,authenticated,service_role; grant select on vault.decrypted_secrets to authenticated')
  await assert.rejects(() => run(migration), /Check the delivery worker/, 'public Vault must block installation')
  await run('rollback; revoke all on vault.decrypted_secrets from authenticated')
  await run('alter function kenki_private.accept_repair(jsonb) security invoker')
  await assert.rejects(() => run(migration), /Check the delivery worker/, 'intake function must run as its owner')
  await run('rollback; alter function kenki_private.accept_repair(jsonb) security definer; alter function kenki_private.accept_repair(jsonb) owner to authenticated')
  await assert.rejects(() => run(migration), /Check the delivery worker/, 'untrusted owner must prevent installation')
  await run('rollback; alter function kenki_private.accept_repair(jsonb) owner to postgres')
  await run(migration)
  assert.deepEqual(await pending(), [],'historical inquiry not queued')
  assert.deepEqual(await rows('select * from cron.schedule_fixture'),[{
    jobname:'kenki-repair-delivery-v1', schedule:'* * * * *', command:'select kenki_private.dispatch_repair_delivery()'}])
  assert.equal((await one("select relrowsecurity from pg_class where oid='kenki_private.repair_delivery'::regclass")).relrowsecurity,true,'RLS')
  console.log('PASS private deployment prerequisites, cron, no backfill')
}

async function checkPermissions() {
  for (const role of ['anon','authenticated','service_role']) {
    for (const privilege of ['SELECT','UPDATE','INSERT','DELETE','TRUNCATE']) {
      const p = await one('select has_table_privilege($1,$2,$3) allowed',[role,table,privilege])
      assert.equal(p.allowed, false, role+' must lack '+privilege)
    }
    for (const fn of ['enqueue_repair_delivery','dispatch_repair_delivery']) {
      const p = await one('select has_function_privilege($1,$2,$3) allowed',[role,'kenki_private.'+fn+'()','EXECUTE'])
      assert.equal(p.allowed, false,role+' must lack '+fn)
    }
    await run('set role '+role)
    await denied('select kenki_transport.http(null::kenki_transport.http_request)')
    await denied('select * from '+table)
    await denied('insert into '+table+' default values')
    await denied('update '+table+' set last_status = 200')
    await denied('delete from '+table)
    await denied('select kenki_private.dispatch_repair_delivery()')
    await run('reset role')
  }
  await run('begin; grant usage on schema kenki_transport to authenticated; grant execute on function kenki_private.dispatch_repair_delivery() to authenticated; set local role authenticated')
  await assert.rejects(() => dispatch(), e => e.code==='42501' && e.message==='Postgres worker required', 'worker role')
  await run('rollback')
  console.log('PASS anon, authenticated, service_role denied; worker also checks current_user')
}

async function checkQueue() {
  await run('set role anon')
  for (const invalid of [{topic:'sales'},{topic:'trade'},{topic:'other'},{consent:false},{owner_id:other}]) {
    assert.equal((await send({...request,...invalid})).ok,false)
  }
  await run('reset role')
  await run('begin; set local role anon')
  assert.equal((await send(request)).ok,true)
  await run('rollback')
  assert.equal((await pending()).length,0,'rolled-back and rejected requests')
  // Deliberately corrupt rows inside a test-only transaction. The real table forbids consent=false.
  await run(`begin; alter table public.repair_inquiries drop constraint repair_inquiries_consent_check;
    insert into public.repair_inquiries(request_key,owner_id,name,company,email,message,consent) values
    (gen_random_uuid(),'${other}','x','','x','x',true),(gen_random_uuid(),'${owner}','x','','x','x',false)`)
  assert.equal((await pending()).length,0,'only consenting fixed owner may enqueue')
  await run('rollback; set role anon')
  assert.deepEqual(await send(request),{ok:true,duplicate:false,quote:null})
  assert.equal((await send(request)).duplicate,true)
  assert.equal((await send({...request,name:'Changed'})).error,'conflict')
  await run('reset role')
  assert.equal((await pending()).length,1)
  assert.deepEqual(await calls(),[],'trigger made no HTTP requests')
  assert.notEqual((await state()).event_id,request.request_key)
  assert.match((await state()).event_id,/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/)
  for (const sql of [`update kenki_private.recipient set owner_id='${other}'`,
     'alter table public.repair_inquiries drop constraint repair_inquiries_consent_check; update public.repair_inquiries set consent=false']) {
    await run('begin; '+sql)
    await dispatch()
    assert.equal((await calls()).length,0,'owner and consent rechecked before sending')
    await run('rollback')
  }
  console.log('PASS rejected submissions, rollback, consent, owner, retry, no HTTP at INSERT')
}

async function checkDelivery() {
  const setSecret = (name,value) => db.query('update vault.decrypted_secrets set decrypted_secret=$1 where name=$2',[value,'kenki_repair_'+name+'_v1'])
  await setSecret('torudake','bad')
  await dispatch()
  assert.equal((await calls()).length,0,'bad credential not sent')
  await setSecret('torudake',token)
  await dispatch()
  assert.equal((await calls()).length,0,'backoff not elapsed')
  await run('update mock.codes set task=200')
  await due()
  await dispatch()
  const job = await state()
  const receipt = await one(`select floor(extract(epoch from received_at))::bigint as timestamp,
    to_char(received_at at time zone 'Asia/Tokyo', 'YYYY年MM月DD日 HH24:MI:SS') as jst
    from public.repair_inquiries where request_key=$1`,[request.request_key])
  const task = {url:endpoint,headers:1,token:'Bearer '+token,payload:{event_id:job.event_id,received_at:Number(receipt.timestamp)}}
  const history = async () => (await calls()).map(({serial,...c}) => c)
  assert.deepEqual(await history(),[task],'only 204 unlocks Chat; exact task body')
  assert.equal(job.task_registered_at,null)
  assert.equal(job.failures,2)
  assert.equal((await one(`select next_attempt_at > now()+interval '110 seconds' as wait from ${table}`)).wait,true)
  await run('update mock.codes set task=204,chat=429')
  await setSecret('chat',chat.replace('chat.googleapis.com','chat.googleapis.com.example.invalid'))
  await due()
  await dispatch()
  assert.ok((await state()).task_registered_at)
  assert.equal((await state()).last_status,0,'invalid Chat URL rejected')
  assert.deepEqual(await history(),[task,task],'invalid destination blocked')
  await setSecret('chat',chat.replace('FAKE-space', 'another-space'))
  await due()
  await dispatch()
  assert.deepEqual(await history(),[task,task],'different Chat space blocked')
  await setSecret('chat',chat)
  await due()
  await dispatch()
  const notice = {url:chat,token:null,headers:0,payload:{
    text:'HPから修理の相談が届きました。\n受付日時　'+receipt.jst+'（日本時間）\nログイン後、社内共有の「修理の受付待ち」を確認してください。\nhttps://torudake-app.com/dashboard'}}
  assert.deepEqual(await history(),[task,task,notice],'Chat gets only a time and login notice')
  assert.equal((await state()).notified_at,null,'429 is not success')
  assert.equal((await state()).last_status,429)
  await run('update mock.codes set chat=-1')
  await due()
  await dispatch()
  assert.equal((await state()).last_status,0,'transport exception isolated')
  assert.doesNotMatch(JSON.stringify(await state()),/private|TEST|Fixture|Bearer|message|googleapis|token=/)
  await run('update mock.codes set chat=200')
  await due()
  await dispatch()
  assert.ok((await state()).notified_at)
  assert.equal((await state()).next_attempt_at,null)
  assert.equal((await send(request)).duplicate,true)
  await dispatch()
  assert.deepEqual(await history(),[task,task,notice,notice],'Chat retries use the exact webhook URL and never resend the task')
  console.log('PASS exact payloads, HTTP statuses, destination allowlist, backoff, recovery, replay suppression')
}

async function checkWaitingLink() {
  const worker = 'kenki_private.dispatch_repair_delivery()'
  const originalOnly = /Expected the original repair notification worker/
  for (const [alteration,expected] of [
    ['set local role authenticated', /Postgres migration required/],
    ['alter function '+worker+' owner to authenticated', originalOnly],
    ['alter function '+worker+' security definer', originalOnly],
  ]) {
    await run('begin; '+alteration)
    await assert.rejects(() => run(waitingLink), expected, alteration)
    await run('rollback')
  }

  const jobs = await pending(), previous = await calls()
  const schedule = await rows('select * from cron.schedule_fixture')
  const definition = () => one(`select prosrc,proacl::text,proconfig,proowner,prosecdef
    from pg_proc where oid='${worker}'::regprocedure`)
  const before = await definition()
  await run(waitingLink)
  await assert.rejects(() => run(waitingLink), originalOnly, 'unexpected worker text must stop migration')
  assert.deepEqual(await definition(), {...before,prosrc:before.prosrc
    .replace('ログイン後、社内共有の「修理の受付待ち」を確認してください。','ログイン後に「修理の受付待ち」が開きます。')
    .replace('https://torudake-app.com/dashboard','https://torudake-app.com/repairs/waiting')},
    'only the notice and fixed link may change')
  assert.deepEqual(await rows('select * from cron.schedule_fixture'),schedule)
  await dispatch()
  assert.deepEqual(await pending(),jobs,'delivered receipts unchanged')
  assert.deepEqual(await calls(),previous,'no historical notices repeated')
  await checkPermissions()

  const fresh = {...request,request_key:crypto.randomUUID()}
  assert.deepEqual(await send(fresh),{ok:true,duplicate:false,quote:null})
  const receipt = await one(`select d.event_id, floor(extract(epoch from i.received_at))::bigint as timestamp,
    to_char(i.received_at at time zone 'Asia/Tokyo', 'YYYY年MM月DD日 HH24:MI:SS') as jst
    from public.repair_inquiries i join ${table} d using (request_key) where i.request_key=$1`, [fresh.request_key])
  await dispatch()
  assert.equal((await send(fresh)).duplicate,true)
  await dispatch()
  assert.deepEqual((await calls()).slice(previous.length).map(({serial,...c}) => c), [
    {url:endpoint,headers:1,token:'Bearer '+token,payload:{event_id:receipt.event_id,received_at:Number(receipt.timestamp)}},
    {url:chat,headers:0,token:null,payload:{
      text:'HPから修理の相談が届きました。\n受付日時　'+receipt.jst+'（日本時間）\nログイン後に「修理の受付待ち」が開きます。\nhttps://torudake-app.com/repairs/waiting'}},
  ],'one fixed waiting URL with no company, inquiry, event or customer data')
  console.log('PASS waiting link migration / grants / delivery history / exact Chat text / no replay')
}

try {
  await install()
  await checkPermissions()
  await checkQueue()
  await checkDelivery()
  await checkWaitingLink()
} catch (error) {
  console.error('FAIL',issue||'baseline',error.message.slice(0,240))
  process.exitCode=1
} finally {
  await db.close()
}
