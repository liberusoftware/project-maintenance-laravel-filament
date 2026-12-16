# Liberu Users & Roles

Shared users, role lookup, user policies, and user factories for Liberu Laravel applications.

## Features

- Shared user model with team-independent role lookup (`HasUserRoles`, `UserRoleLookup`)
- User authorization policy (`UserPolicy`)
- Shared user factory (`UserFactory`) and base users table migration

## Installation

```bash
composer require liberusoftware/users-roles
```

Register `Liberu\Foundation\UsersRoles\UsersRolesServiceProvider` explicitly in your application's `bootstrap/providers.php`.

## Testing

```bash
composer test
```
