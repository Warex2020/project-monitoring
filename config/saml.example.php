<?php
/**
 * SAML / ADFS configuration template.
 *
 * Copy this file to config/saml.php and fill in the values for your environment.
 * The file is loaded by api/lib/Auth.php via App\Config::saml().
 *
 * The SP-side SAML metadata (entity ID, ACS URL, certificates) lives in
 * SimpleSAMLphp itself (authsources.php / saml20-idp-remote.php). This file
 * only references the SimpleSAMLphp installation and tells the dashboard
 * how to map ADFS claims onto its internal role model.
 */

return [
    /*
     * Full filesystem path to SimpleSAMLphp's autoloader.
     * Example for a default Windows install:
     *   C:\\inetpub\\simplesamlphp\\lib\\_autoload.php
     */
    'simplesamlphp_autoload' => 'C:\\inetpub\\simplesamlphp\\lib\\_autoload.php',

    /*
     * Authentication source name from SimpleSAMLphp's config/authsources.php.
     * Typically "default-sp" for a single ADFS integration.
     */
    'auth_source' => 'default-sp',

    /*
     * Default URL to redirect to after a successful login when the caller
     * does not provide a ?returnTo= parameter.
     */
    'default_return_to' => '/',

    /*
     * Claim mappings. ADFS by default issues claims using the
     * "http://schemas.xmlsoap.org/..." URIs, but transformations in the
     * relying party trust can also send short attribute names.
     * The first non-empty value found wins.
     */
    'claim_username'    => 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/upn',
    'claim_displayname' => 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/name',
    'claim_email'       => 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress',
    'claim_groups'      => 'http://schemas.xmlsoap.org/claims/Group',

    /*
     * Group -> role mapping. Any user whose group claim matches one of the
     * admin_groups becomes role "admin" (full write access). Users matching
     * user_groups become "user" (write access, no privileged endpoints).
     * Anyone else becomes "guest" (read-only).
     *
     * Comparison is case-insensitive. Use the exact group name as ADFS sends
     * it, e.g. "DOMAIN\\IT-Admins" or "CN=IT-Admins,OU=Groups,...".
     */
    'admin_groups' => [
        'DOMAIN\\IT-Project-Admins',
    ],
    'user_groups'  => [
        'DOMAIN\\IT-Project-Users',
    ],

    /*
     * Optional: development bypass. When SimpleSAMLphp is not installed yet
     * and dev_mode is true, /api/login establishes a fake session so the
     * dashboard can be exercised locally.
     *
     * !! Never enable on production. !!
     */
    'dev_mode'         => false,
    'dev_username'     => 'dev.user',
    'dev_displayname'  => 'Dev User',
    'dev_groups'       => ['DOMAIN\\IT-Project-Admins'],
    'dev_role'         => 'admin',
];
