<?php
/**
 * One-off LDAP sync for DAViCal (like scripts/cron-sync-ldap.php, but prints
 * the messages, binds group calendars into the members' homes and invalidates
 * the local passwords of LDAP accounts).
 *
 * Usage: php /usr/local/share/davical-ldap-sync.php
 */
$_SERVER['SERVER_NAME'] = getenv('DAVICAL_SERVER_NAME') ?: 'davical';
chdir('/usr/share/davical/htdocs');
require_once './always.php';

if (!function_exists('sync_LDAP') || empty($c->authenticate_hook['config'])) {
  fwrite(STDERR, "LDAP is not configured (DAVICAL_LDAP_URI empty) – nothing to do.\n");
  exit(0);
}

$ldap = getStaticLdap();
if (!$ldap->valid) {
  fwrite(STDERR, "LDAP server unreachable or bind failed:\n  " . implode("\n  ", $c->messages) . "\n");
  exit(1);
}

/**
 * Binds the calendars of each group into the homes of its members:
 * /<group>/<calendar>/ appears as /<member>/<group>-<calendar>/ with the
 * display name "<calendar> (<group>)".
 *
 * Only members with read access to the calendar get a binding; calendars and
 * privileges are maintained by the admin in the UI. Bindings managed by the
 * sync are identified by dav_owner_id = group; other bindings are never
 * touched. Local groups (DAVICAL_LDAP_LOCAL_GROUPS) are left out.
 *
 * With $remove = true all bindings managed by the sync are removed.
 */
function sync_group_calendar_bindings(bool $remove = false): void {
  global $c;

  $local    = array_change_key_case($c->do_not_sync_group_from_ldap ?? [], CASE_LOWER);
  $is_local = fn (string $group) => isset($local[strtolower($group)]);
  $leaf     = "substring(c.dav_name from '^/[^/]+/([^/]+)/$')";

  // Desired: active group × active member × group calendar with read access (none on remove)
  $want = [];
  if (!$remove) {
    $qry = new AwlQuery("
        SELECT g.principal_id AS group_id, g.username AS grp, c.collection_id,
               '/' || m.username || '/' || g.username || '-' || $leaf || '/' AS dav_name,
               '/' || m.username || '/' AS parent_container,
               -- '<calendar> (<group>)': stays readable when clients truncate the end
               coalesce(nullif(c.dav_displayname, ''), $leaf)
                 || ' (' || coalesce(nullif(g.displayname, ''), g.username) || ')' AS displayname
          FROM dav_principal g
          JOIN group_member gm ON gm.group_id = g.principal_id
          JOIN dav_principal m ON m.principal_id = gm.member_id AND m.type_id = 1 AND m.user_active
          JOIN collection c ON c.user_no = g.user_no AND c.is_calendar
                           AND c.dav_name ~ ('^/' || g.username || '/[^./][^/]*/$')
         WHERE g.type_id = 3 AND g.user_active
           AND (path_privs(m.principal_id, c.dav_name, 2) & privilege_to_bits(ARRAY['DAV::read'])) <> 0::BIT(24)");
    $qry->Exec('ldap-sync', __LINE__, __FILE__);
    while ($row = $qry->Fetch()) {
      if (!$is_local($row->grp)) $want[$row->dav_name] = $row;
    }
  }

  // Current: bindings owned by a group
  $have = [];
  $qry = new AwlQuery("
      SELECT b.bind_id, b.dav_name, b.bound_source_id, b.dav_displayname, b.dav_owner_id, g.username AS grp
        FROM dav_binding b
        JOIN dav_principal g ON g.principal_id = b.dav_owner_id AND g.type_id = 3");
  $qry->Exec('ldap-sync', __LINE__, __FILE__);
  while ($row = $qry->Fetch()) {
    if (!$is_local($row->grp)) $have[$row->dav_name] = $row;
  }

  $added = $updated = $removed = $skipped = [];

  foreach ($have as $name => $b) {
    if (isset($want[$name])) continue;
    (new AwlQuery('DELETE FROM dav_binding WHERE bind_id = :id', [':id' => $b->bind_id]))
      ->Exec('ldap-sync', __LINE__, __FILE__);
    $removed[] = $name;
  }

  foreach ($want as $name => $w) {
    $params = [
      ':source'  => $w->collection_id,
      ':owner'   => $w->group_id,
      ':display' => $w->displayname,
    ];
    if (isset($have[$name])) {
      $h = $have[$name];
      if ($h->bound_source_id != $w->collection_id || $h->dav_owner_id != $w->group_id
          || $h->dav_displayname !== $w->displayname) {
        (new AwlQuery('UPDATE dav_binding SET bound_source_id = :source, dav_owner_id = :owner,
                              dav_displayname = :display WHERE bind_id = :id',
                      $params + [':id' => $h->bind_id]))->Exec('ldap-sync', __LINE__, __FILE__);
        $updated[] = $name;
      }
      continue;
    }

    // Path already taken (user's own calendar or another binding)?
    $q = new AwlQuery('SELECT 1 FROM dav_binding WHERE dav_name = :n1
                       UNION ALL SELECT 1 FROM collection WHERE dav_name = :n2',
                      [':n1' => $name, ':n2' => $name]);
    if ($q->Exec('ldap-sync', __LINE__, __FILE__) && $q->rows() > 0) {
      $skipped[] = $name;
      continue;
    }

    (new AwlQuery('INSERT INTO dav_binding (bound_source_id, dav_owner_id, parent_container, dav_name, dav_displayname)
                   VALUES (:source, :owner, :parent, :name, :display)',
                  $params + [':parent' => $w->parent_container, ':name' => $name]))
      ->Exec('ldap-sync', __LINE__, __FILE__);
    $added[] = $name;
  }

  if ($added)   $c->messages[] = '- group calendars bound: ' . implode(', ', $added);
  if ($updated) $c->messages[] = '- group calendar bindings updated: ' . implode(', ', $updated);
  if ($removed) $c->messages[] = '- group calendar bindings removed: ' . implode(', ', $removed);
  if ($skipped) $c->messages[] = '- group calendars skipped, path taken: ' . implode(', ', $skipped);
}

try {
  sync_LDAP();
  sync_LDAP_groups();
  // Group memberships -> calendar bindings: true (default) | false | remove
  $mode = strtolower(trim(getenv('DAVICAL_LDAP_GROUP_TO_BINDINGS_SYNC') ?: 'true'));
  switch ($mode) {
    case 'true':   sync_group_calendar_bindings();     break;
    case 'remove': sync_group_calendar_bindings(true); break;
    case 'false':  break;
    default:
      $c->messages[] = "- WARNING: DAVICAL_LDAP_GROUP_TO_BINDINGS_SYNC='$mode' invalid (true|false|remove), bindings unchanged";
  }
} catch (Throwable $e) {
  // Exit code != 0 so the loop retries after DAVICAL_LDAP_SYNC_RETRY
  fwrite(STDERR, 'LDAP sync aborted: ' . $e->getMessage() . "\n");
  exit(1);
}

// With authenticate_hook['optional'] DAViCal checks the local password first.
// So that only LDAP passwords are valid, all non-local accounts get a value
// that session_validate_password() never accepts.
$local  = array_keys($c->do_not_sync_from_ldap ?? []);
$params = [];
foreach (array_values($local) as $i => $u) $params[":l$i"] = strtolower($u);
$exclude = $params ? 'AND lower(username) NOT IN (' . implode(',', array_keys($params)) . ')' : '';
$qry = new AwlQuery("UPDATE usr SET password = '!ldap' WHERE password IS DISTINCT FROM '!ldap' $exclude", $params);
if ($qry->Exec('ldap-sync', __LINE__, __FILE__) && $qry->rows() > 0) {
  $c->messages[] = sprintf('- local passwords disabled: %d account(s)', $qry->rows());
}

echo implode("\n", $c->messages), "\n";
