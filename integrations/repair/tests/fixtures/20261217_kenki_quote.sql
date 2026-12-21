-- One-time addition. No change to the existing estimate tables, grants, or policies.
begin;
create schema kenki_private;
revoke all on schema kenki_private from public, anon, authenticated;
create table kenki_private.recipient(singleton boolean primary key check(singleton), owner_id uuid not null);
revoke all on kenki_private.recipient from public,anon,authenticated;
alter table kenki_private.recipient enable row level security;
-- Refuse an ambiguous or unexpected installation. The chosen recipient never changes with data.
do $$
declare operator_id uuid;
begin
  select min(user_id::text)::uuid into operator_id from public.estimates
    having count(*)=8 and count(user_id)=8 and count(distinct user_id)=1;
  if operator_id is null then raise exception 'Recipient requires explicit confirmation'; end if;
  insert into kenki_private.recipient values(true,operator_id);
end $$;

create table public.repair_inquiries(
  request_key uuid primary key,
  owner_id uuid not null,
  received_at timestamptz not null default now(),
  name text not null, company text not null, email text not null,
  message text not null, quote jsonb, consent boolean not null check(consent),
  policy_version text not null default '2026-12-17',
  check (quote is null or jsonb_typeof(quote)='object')
);
create index repair_recipient_date on public.repair_inquiries(owner_id,received_at desc);
create index repair_received on public.repair_inquiries(received_at);
alter table public.repair_inquiries enable row level security;
revoke all on public.repair_inquiries from public,anon,authenticated;
grant select on public.repair_inquiries to authenticated;
create policy assigned_operator_reads on public.repair_inquiries for select to authenticated
using (owner_id=(select auth.uid()));

create function kenki_private.compute_quote(p_minutes text,p_kind text)
returns jsonb language plpgsql stable security definer set search_path='' as $$
declare
  slot int; amount int; high_amount int; basis text;
begin
  if p_kind is null or p_kind not in ('weld','straighten','repair')
     or p_minutes is null or p_minutes not in ('10','20','30','40','50','60','other')
  then return null; end if;
  if p_minutes in ('50','other') then
    basis:='manual';
    if p_minutes='50' then amount:=5500; high_amount:=6600; end if;
  else
    slot:=case when p_minutes='40' then 45 else p_minutes::int end;
    with candidates as (
      select e.total_with_tax,concat_ws(' ',e.title,e.work_description) as job
      from public.estimates e join kenki_private.recipient r on r.owner_id=e.user_id
      where e.pricing_mode='short' and e.short_work_option_id=slot
        and e.estimate_date <= (current_timestamp at time zone 'Asia/Tokyo')::date
        and (e.status in ('won','done') or (e.status='presented' and
          (e.valid_until is null or e.valid_until >= (current_timestamp at time zone 'Asia/Tokyo')::date)))
        and e.total_with_tax>0
    )
    select (round((percentile_cont(0.5) within group(order by total_with_tax))::numeric/100)*100)::int
      into amount from candidates
    where job ~ '(農機|農業用|農作業|トラクタ|コンバイン|田植|耕運|耕うん|耕耘|管理機|刈払|草刈|畦塗|播種|代かき|ハロー|ロータリ|収穫機)'
      and job !~ '(新規製作|製造|新造|組立作業|除草剤散布)'
      and p_kind=case
        when job ~ '(溶接|肉盛|溶着|ろう付)' then 'weld'
        when job ~ '(曲がり|曲り|矯正|歪み|ひずみ|歪取|曲げ直|プレス修正)' then 'straighten'
        when job ~ '(修理|補修|交換|修繕|修復|調整|直し)' then 'repair'
      end
    having count(*)>=3;
    if amount is null or amount<100 then
      basis:='standard';
      amount:=case slot when 10 then 2200 when 20 then 3300 when 30 then 4400 when 45 then 5500 when 60 then 6600 end;
    else basis:='history'; end if;
    high_amount:=amount;
  end if;
  return jsonb_build_object('minutes',p_minutes,'kind',p_kind,'basis',basis,'low',amount,'high',high_amount);
end $$;

create function kenki_private.accept_repair(p_request jsonb)
returns jsonb language plpgsql security definer set search_path='' as $$
declare
  picked jsonb; verified jsonb; recipient_id uuid; k uuid;
  old public.repair_inquiries%rowtype;
  invalid constant jsonb:='{"ok":false,"error":"invalid"}'::jsonb;
  mail text; nm text; company_name text; msg text;
begin
  if p_request is null or jsonb_typeof(p_request)<>'object' or octet_length(p_request::text)>24576
    then return invalid; end if;
  if p_request - array['request_key','topic','name','email','message','company','quote','consent'] <> '{}'::jsonb
     or p_request->'consent' is distinct from 'true'::jsonb
     or p_request->>'topic' is distinct from 'repair'
     or not (p_request ? 'quote')
     or exists (select 1 from unnest(array['request_key','name','email','company','message']) t(field)
                   where jsonb_typeof(p_request->field) is distinct from 'string')
     or p_request->>'request_key' !~ '^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'
    then return invalid; end if;
  nm:=btrim(p_request->>'name'); company_name:=btrim(p_request->>'company');
  mail:=btrim(p_request->>'email'); msg:=btrim(p_request->>'message');
  if length(nm) not between 1 and 80 or length(company_name)>100
     or nm !~ '[^[:space:]　]' or msg !~ '[^[:space:]　]'
     or (nm||company_name||mail) ~ '[[:cntrl:]]'
     or length(mail)>254 or mail !~ '^[^@[:space:]<>"]+@[^@[:space:]<>"]+[.][^@[:space:]<>"]+$'
     or length(msg) not between 1 and 2000
     or translate(msg,E'\r\n\t','') ~ '[[:cntrl:]]'
    then return invalid; end if;
  picked:=nullif(p_request->'quote','null'::jsonb);
  k:=(p_request->>'request_key')::uuid;
  select owner_id into strict recipient_id from kenki_private.recipient;
  -- Serialize the limited write path for idempotence and rate checks.
  perform pg_advisory_xact_lock(17571,20261217);
  select * into old from public.repair_inquiries where request_key=k and owner_id=recipient_id;
  if found then
    if (old.name,old.company,old.email,old.message,old.quote)
        is distinct from (nm,company_name,mail,msg,picked)
      then return '{"ok":false,"error":"conflict"}'::jsonb; end if;
    return jsonb_build_object('ok',true,'duplicate',true,'quote',picked);
  end if;
  if picked is not null then
    verified:=kenki_private.compute_quote(picked->>'minutes',picked->>'kind');
    if verified is null then return invalid; end if;
    if verified is distinct from picked then return '{"ok":false,"error":"changed"}'::jsonb; end if;
  end if;
  if (select count(*)>=60 or count(*) filter (where lower(email)=lower(mail))>=4
        from public.repair_inquiries where received_at>now()-interval '10 minutes') then
    return '{"ok":false,"error":"limited"}'::jsonb;
  end if;
  insert into public.repair_inquiries(request_key,owner_id,name,company,email,message,quote,consent)
    values(k,recipient_id,nm,company_name,mail,msg,verified,true);
  return jsonb_build_object('ok',true,'duplicate',false,'quote',verified);
end $$;

create function public.kenki_quote(p_minutes text,p_kind text) returns jsonb
 language sql stable security invoker set search_path='' as $$
  select kenki_private.compute_quote(p_minutes,p_kind);
$$;
create function public.kenki_contact(p_request jsonb) returns jsonb
 language sql security invoker set search_path='' as $$
  select kenki_private.accept_repair(p_request);
$$;
revoke execute on function kenki_private.compute_quote(text,text),kenki_private.accept_repair(jsonb),
 public.kenki_quote(text,text),public.kenki_contact(jsonb) from public,anon,authenticated;
grant usage on schema kenki_private to anon,authenticated;
grant execute on function kenki_private.compute_quote(text,text),kenki_private.accept_repair(jsonb),
 public.kenki_quote(text,text),public.kenki_contact(jsonb) to anon,authenticated;
notify pgrst, 'reload schema';
commit;
