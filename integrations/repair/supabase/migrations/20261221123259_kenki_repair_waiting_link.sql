-- 帳簿で /repairs/waiting が利用可能になった後に実行する。
-- 配信関数の旧案内だけを差し替え、実行権限・配信履歴・cron はそのままにする。
do $waiting_link$
declare
  old_notice constant text := $old$'ログイン後、社内共有の「修理の受付待ち」を確認してください。' || chr(10) ||
            'https://torudake-app.com/dashboard'$old$;
  new_notice constant text := $new$'ログイン後に「修理の受付待ち」が開きます。' || chr(10) ||
            'https://torudake-app.com/repairs/waiting'$new$;
  definition text;
begin
  if current_user <> 'postgres' then
    raise insufficient_privilege using message = 'Postgres migration required';
  end if;

  select pg_catalog.pg_get_functiondef(p.oid) into definition
  from pg_catalog.pg_proc p
  where p.oid = 'kenki_private.dispatch_repair_delivery()'::regprocedure
    and pg_catalog.pg_get_userbyid(p.proowner) = 'postgres'
    and not p.prosecdef;

  if not found or cardinality(string_to_array(definition, old_notice)) <> 2 then
    raise exception 'Expected the original repair notification worker';
  end if;

  execute replace(definition, old_notice, new_notice);
end
$waiting_link$;
