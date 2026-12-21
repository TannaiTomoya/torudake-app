-- 前提: postgres で実行。既存の修理受付、Vault、pg_cron、kenki_transport.http が必要。
-- http 拡張を専用スキーマに置き、公開ロールには USAGE を許可しない。鍵は Vault だけで管理する。
-- 既存の受付行を読み出しての一括登録はしない。初回導入用SQLは再実行しない。
begin;

do $preflight$
begin
  if current_user <> 'postgres'
     or not exists (
         select 1 from pg_proc where oid='kenki_private.accept_repair(jsonb)'::regprocedure
           and prosecdef and pg_get_userbyid(proowner)='postgres'
     )
     or not has_schema_privilege('postgres', 'kenki_transport', 'USAGE')
     or not has_function_privilege('postgres', 'kenki_transport.http(kenki_transport.http_request)', 'EXECUTE')
     or exists (
       select 1 from (values ('anon'), ('authenticated'), ('service_role')) as roles(role_name)
       where has_schema_privilege(role_name, 'kenki_transport', 'USAGE')
          or (role_name <> 'service_role' and has_table_privilege(role_name, 'vault.decrypted_secrets', 'SELECT'))
     ) then
    raise exception 'Check the delivery worker, HTTP and Vault grants';
  end if;
end
$preflight$;

-- 通信先や本文、顧客情報、資格情報は保存しない。原票キーはDB内部だけで使う。
create table kenki_private.repair_delivery (
  request_key uuid primary key,
  event_id uuid not null unique default gen_random_uuid(),
  task_registered_at timestamptz,
  notified_at timestamptz,
  next_attempt_at timestamptz default now(),
  failures integer not null default 0 check (failures >= 0),
  last_status integer,
  check (request_key <> event_id),
  check (notified_at is null or task_registered_at is not null),
  check ((notified_at is null) = (next_attempt_at is not null))
);
alter table kenki_private.repair_delivery enable row level security;
revoke all on kenki_private.repair_delivery from public, anon, authenticated, service_role;
create index repair_delivery_due on kenki_private.repair_delivery (next_attempt_at)
  where notified_at is null;

-- 既存の受理関数と同じトランザクション。ここで外部通信をすると受付そのものが止まる。
create function kenki_private.enqueue_repair_delivery()
returns trigger language plpgsql security invoker set search_path = '' as $enqueue$
begin
  if new.consent is true and exists (
    select 1 from kenki_private.recipient as r where r.singleton and r.owner_id = new.owner_id
  ) then
    insert into kenki_private.repair_delivery (request_key)
    values (new.request_key) on conflict (request_key) do nothing;
  end if;
  return new;
end
$enqueue$;
revoke all on function kenki_private.enqueue_repair_delivery() from public, anon, authenticated, service_role;

create trigger enqueue_repair_delivery
after insert on public.repair_inquiries
for each row execute function kenki_private.enqueue_repair_delivery();

-- cron が毎分起動。カードはイベントIDで照合し、通知は成功済みの行を除外する。
-- HTTP拡張の標準タイムアウトを用い、受付側の許容数（10分60件）を上回る処理枠を取る。
create function kenki_private.dispatch_repair_delivery()
returns void language plpgsql security invoker
set search_path = ''
as $dispatch$
declare
  item record;
  chat boolean;
  target text;
  credential text;
  headers kenki_transport.http_header[];
  payload jsonb;
  result integer;
  next_chat timestamptz;
  stop_after timestamptz := clock_timestamp() + interval '35 seconds';
begin
  if current_user <> 'postgres' then
    raise insufficient_privilege using message = 'Postgres worker required';
  end if;
  if not pg_try_advisory_xact_lock(17571, 20261221) then
    return;
  end if;

  for item in
    select d.event_id, d.task_registered_at, i.received_at
    from kenki_private.repair_delivery as d
    join public.repair_inquiries as i on i.request_key = d.request_key
    join kenki_private.recipient as r on r.singleton and r.owner_id = i.owner_id
    where i.consent is true and d.notified_at is null and d.next_attempt_at <= now()
    order by d.next_attempt_at, d.event_id
    limit 12 for update of d skip locked
  loop
    exit when clock_timestamp() >= stop_after;
    chat := item.task_registered_at is not null;
    loop
      result := 0;
      begin
        if not chat then
          select decrypted_secret into strict credential
          from vault.decrypted_secrets where name = 'kenki_repair_torudake_v1';
          if credential is null or credential !~ '^[a-f0-9]{64}$' then
            raise exception 'Invalid intake credential';
          end if;
          target := 'https://torudake-app.com/api/intake/repair';
          headers := array[row('Authorization', 'Bearer ' || credential)::kenki_transport.http_header];
          payload := jsonb_build_object(
            'event_id', item.event_id,
            'received_at', floor(extract(epoch from item.received_at))::bigint
          );
        else
          select decrypted_secret into strict credential
          from vault.decrypted_secrets where name = 'kenki_repair_chat_v1';
          if credential is null or length(credential) > 2048
             or encode(sha256(convert_to(split_part(credential, '/', 6), 'UTF8')), 'hex') <> 'ef6f54ef217b358a16d5a7b35ef46229bed4020e47ad0dde623b7e8e148b3f77'
             or credential !~ '^https://chat[.]googleapis[.]com/v1/spaces/[A-Za-z0-9_-]+/messages[?]key=[A-Za-z0-9_~.%+=-]+&token=[A-Za-z0-9_~.%+=-]+$' then
            raise exception 'Invalid Chat destination';
          end if;
          -- Google Chat の受信 Webhook は requestId を付けると 400 を返す。
          target := credential;
          headers := array[]::kenki_transport.http_header[];
          payload := jsonb_build_object('text',
            'HPから修理の相談が届きました。' || chr(10) ||
            '受付日時　' || to_char(item.received_at at time zone 'Asia/Tokyo', 'YYYY年MM月DD日 HH24:MI:SS') ||
            '（日本時間）' || chr(10) ||
            'ログイン後、社内共有の「修理の受付待ち」を確認してください。' || chr(10) ||
            'https://torudake-app.com/dashboard');
          if next_chat > clock_timestamp() then
            perform pg_sleep(greatest(0, extract(epoch from next_chat - clock_timestamp())));
          end if;
        end if;

        -- 返答本文・例外には秘密が含まれ得る。結果コードだけを扱う。
        select h.status into strict result from kenki_transport.http(
          row('POST', target, headers, 'application/json', payload::text)::kenki_transport.http_request
        ) as h;
      exception when others then
        result := 0;
      end;

      if not chat and result = 204 then
        update kenki_private.repair_delivery
        set task_registered_at = clock_timestamp(), failures = 0, last_status = 204
        where event_id = item.event_id;
        chat := true;
        continue;
      end if;

      if chat then
        next_chat := clock_timestamp() + interval '1 second';
      end if;
      if chat and result = 200 then
        update kenki_private.repair_delivery
        set notified_at = clock_timestamp(), next_attempt_at = null, failures = 0, last_status = 200
        where event_id = item.event_id;
      else
        -- 段階ごとに1、2、4…最大60分の間隔。未送信は消さない。
        update kenki_private.repair_delivery
        set failures = failures + 1, last_status = coalesce(result, 0),
            next_attempt_at = clock_timestamp() + interval '1 minute' * least(60, 1 << least(failures, 6))
        where event_id = item.event_id;
      end if;
      exit;
    end loop;
  end loop;
end
$dispatch$;
revoke all on function kenki_private.dispatch_repair_delivery() from public, anon, authenticated, service_role;

select cron.schedule('kenki-repair-delivery-v1', '* * * * *', 'select kenki_private.dispatch_repair_delivery()');
commit;
