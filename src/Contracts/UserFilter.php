<?php

declare(strict_types=1);

namespace FlowDesigner\Contracts;

/**
 * Optional: implement it on your Directory to check "specific people" of a schema against the tenant.
 * A designer of one tenant could otherwise type ids of people of another tenant into "who → users" and
 * send them tasks and notifications. The engine keeps only the ids you return.
 *
 *   final class MyDirectory implements Directory, UserFilter {
 *       public function allowedUsers(string $tenant, array $ids): array {
 *           return User::where('tenant_id', $tenant)->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (string) $id)->all();
 *       }
 *   }
 */
interface UserFilter
{
    /**
     * @param list<string> $ids
     * @return list<string> The ids that belong to the tenant
     */
    public function allowedUsers(string $tenant, array $ids): array;
}
