# webshoptools

[![Run unit tests](https://github.com/greenpeace-cee/webshoptools/actions/workflows/unit-tests.yml/badge.svg)](https://github.com/greenpeace-cee/webshoptools/actions/workflows/unit-tests.yml)

This CiviCRM extension provides some behind-the-scenes tooling for an activity-based webshop process.

The extension is licensed under [AGPL-3.0](LICENSE.txt).

## Requirements

* PHP 8.5+
* CiviCRM 6.21+

## Installation (Web UI)

This extension has not yet been published for installation via the web UI.

## Installation (CLI, Zip)

Sysadmins and developers may download the `.zip` file for this extension and
install it with the command-line tool [cv](https://github.com/civicrm/cv).

```bash
cd <extension-dir>
cv dl webshoptools@https://github.com/greenpeace-cee/webshoptools/archive/master.zip
```

## Installation (CLI, Git)

Sysadmins and developers may clone the [Git](https://en.wikipedia.org/wiki/Git) repo for this extension and
install it with the command-line tool [cv](https://github.com/civicrm/cv).

```bash
git clone https://github.com/greenpeace-cee/webshoptools.git
cv en webshoptools
```

## Usage

* Subject of "Webshop Order" activities is automatically generated based on the
  template `{order_type}[ {shirt_type}/{shirt_size}] {number_of_items}x`
* Webshop orders are validated. The activity forms reject invalid orders.
  Other changes (API, SearchKit) log a warning, or are rejected if the setting
  `webshoptools_validation` is `enforce`.

## Development

Run the tests in a buildkit/civibuild environment:

```bash
CIVICRM_UF=UnitTests phpunit9
```
