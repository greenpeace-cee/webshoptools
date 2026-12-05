<?php

use CRM_Webshoptools_ExtensionUtil as E;

return [
  'webshoptools_validation' => [
    'name' => 'webshoptools_validation',
    'type' => 'String',
    'html_type' => 'select',
    'default' => 'warn',
    'add' => '2.0',
    'title' => E::ts('Webshop order validation'),
    'description' => E::ts('What to do when a webshop order is saved with invalid values outside the activity forms (API, SearchKit, imports): log a warning, or reject the change. The activity forms always reject it.'),
    'is_domain' => 1,
    'is_contact' => 0,
    'options' => [
      'warn' => E::ts('Log a warning'),
      'enforce' => E::ts('Reject the change'),
    ],
  ],
];
