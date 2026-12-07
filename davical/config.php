<?php
// DAViCal configuration – values come from the container environment variables.
$env = function (string $k, string $d = '') { $v = getenv($k); return ($v === false || $v === '') ? $d : $v; };

$c->pg_connect[] = sprintf(
  "host=%s port=%s dbname=%s user=%s password=%s",
  $env('DAVICAL_DB_HOST', 'davical-db'),
  $env('DAVICAL_DB_PORT', '5432'),
  $env('DAVICAL_DB_NAME', 'davical'),
  $env('DAVICAL_APP_USER', 'davical_app'),
  $env('DAVICAL_APP_PASSWORD')
);

$c->system_name      = $env('DAVICAL_SYSTEM_NAME', 'DAViCal CalDAV Server');
$c->admin_email      = $env('DAVICAL_ADMIN_EMAIL', 'admin@example.invalid');
$c->default_locale   = $env('DAVICAL_LOCALE', 'de_DE');
$c->local_tzid       = $env('TZ', 'Europe/Berlin');
$c->enable_row_linking = true;
$c->collections_always_exist = false;
$c->home_calendar_name  = 'calendar';
$c->home_addressbook_name = 'addresses';

// ---------------------------------------------------------------------------
// LDAP authentication (active as soon as DAVICAL_LDAP_URI is set).
// Users and groups come from LDAP; accounts in DAVICAL_LDAP_LOCAL_USERS
// (default: admin) stay local and are never touched by the sync.
// ---------------------------------------------------------------------------
if ($env('DAVICAL_LDAP_URI') !== '') {
  $list = fn (string $v, string $sep = ',') => array_values(array_filter(array_map('trim', explode($sep, $v)), 'strlen'));
  $local_users = $list($env('DAVICAL_LDAP_LOCAL_USERS', 'admin'));

  $c->authenticate_hook['call'] = 'LDAP_check';
  // Local DB passwords are checked first (required for admin). For LDAP users
  // the sync service sets the local password to an invalid value.
  $c->authenticate_hook['optional'] = true;

  $ldap = [
    'uri'             => $env('DAVICAL_LDAP_URI'),          // e.g. ldaps://ldap.example.org
    // Ignored when 'uri' is set, but prevent "Undefined array key" warnings.
    'host'            => '',
    'port'            => '',
    'protocolVersion' => 3,
    'optReferrals'    => 0,
    'networkTimeout'  => 10,
    'bindDN'          => $env('DAVICAL_LDAP_BIND_DN'),
    'passDN'          => $env('DAVICAL_LDAP_BIND_PW'),
    // Separate multiple base DNs with ';' – ',' is part of the DN itself.
    'baseDNUsers'     => $list($env('DAVICAL_LDAP_USER_BASE'), ';'),
    'filterUsers'     => $env('DAVICAL_LDAP_USER_FILTER', '(objectClass=inetOrgPerson)'),
    'mapping_field'   => [
      'username' => $env('DAVICAL_LDAP_USER_ATTR', 'uid'),   // AD: sAMAccountName
      'modified' => $env('DAVICAL_LDAP_MODIFIED_ATTR', 'modifyTimestamp'),
      'fullname' => $env('DAVICAL_LDAP_FULLNAME_ATTR', 'cn'),
      'email'    => $env('DAVICAL_LDAP_EMAIL_ATTR', 'mail'),
    ],
    'default_value'   => ['date_format_type' => 'E', 'locale' => $env('DAVICAL_LOCALE', 'de_DE')],
    // Split LDAP timestamp "YYYYmmddHHMMSS..."
    'format_updated'  => ['Y' => [0, 4], 'm' => [4, 2], 'd' => [6, 2], 'H' => [8, 2], 'M' => [10, 2], 'S' => [12, 2]],
  ];
  if (strtolower($env('DAVICAL_LDAP_STARTTLS', 'false')) === 'true') {
    $ldap['startTLS'] = true;  // the driver only checks isset()
  }
  if ($env('DAVICAL_LDAP_GROUP_BASE') !== '') {
    $ldap['baseDNGroups']        = $list($env('DAVICAL_LDAP_GROUP_BASE'), ';');
    $ldap['filterGroups']        = $env('DAVICAL_LDAP_GROUP_FILTER', '(objectClass=groupOfNames)');
    $ldap['group_mapping_field'] = [
      'name'     => $env('DAVICAL_LDAP_GROUP_NAME_ATTR', 'cn'),
      'fullname' => $env('DAVICAL_LDAP_GROUP_FULLNAME_ATTR', 'cn'),
      'members'  => $env('DAVICAL_LDAP_GROUP_MEMBER_ATTR', 'member'), // posixGroup: memberUid
    ];
  }
  $c->authenticate_hook['config'] = $ldap;

  $c->do_not_sync_from_ldap       = array_fill_keys($local_users, true);
  $c->do_not_sync_group_from_ldap = array_fill_keys($list($env('DAVICAL_LDAP_LOCAL_GROUPS')), true);

  include('drivers_ldap.php');
}
