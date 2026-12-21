<?php

namespace App\Domain\Websites;

use App\Models\Organization;
use App\Support\ResourceNames;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

final class WebsiteNames
{
    /** The organization lock serializes creation and renaming, including stale repeatable-read snapshots. */
    public function forOrganization(Organization $organization, string $name, ?string $except = null): string
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Website names must be checked inside their write transaction.');
        }
        Organization::whereKey($organization->id)->lockForUpdate()->firstOrFail();
        $name = ResourceNames::display($name, 'website');
        $sites = $organization->websites()->orderBy('id')->lockForUpdate()->get(['id', 'name']);
        $current = $except ? $sites->firstWhere('id', $except) : null;
        // Preserve existing ambiguous names when unrelated settings are saved.
        // New registrations and changes to another reserved name remain blocked.
        if ($current && ResourceNames::key($current->name) === ResourceNames::key($name)) {
            return $name;
        }
        foreach ($sites as $site) {
            if ($site->id !== $except && ResourceNames::key($site->name) === ResourceNames::key($name)) {
                throw ValidationException::withMessages(['name' => 'This organization already has a website with this name. Choose a different name.']);
            }
        }

        return $name;
    }

    /** @return list<array{organization_id:string,name:string,website_ids:list<string>}> */
    public function duplicates(): array
    {
        $duplicates = [];
        Organization::select('id')->orderBy('id')->chunkById(100, function ($organizations) use (&$duplicates): void {
            foreach ($organizations as $organization) {
                $groups = [];
                foreach ($organization->websites()->orderBy('id')->get(['id', 'name']) as $website) {
                    $key = ResourceNames::key($website->name);
                    $groups[$key] ??= ['organization_id' => $organization->id, 'name' => $website->name, 'website_ids' => []];
                    $groups[$key]['website_ids'][] = $website->id;
                }
                foreach ($groups as $group) {
                    if (count($group['website_ids']) > 1) {
                        $duplicates[] = $group;
                    }
                }
            }
        });

        return $duplicates;
    }
}
