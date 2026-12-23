<?php

declare(strict_types=1);

use App\Models\User;

require_once __DIR__.'/BrowserSeedHelpers.php';

it('collapses the breadcrumb to a link back to the parent on phones', function (string $scheme, int $width): void {
    $owner = User::factory()->create(['locale' => 'en']);
    $organisation = createOrganisationWithOwner($owner, ['name' => 'Acme workspace']);
    $this->actingAs($owner);
    $parent = route('organisations.show', $organisation, false);
    $pending = visit(route('organisations.settings', $organisation, false));
    $page = ($scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())->resize($width, 844);
    $parentCrumb = 'nav[aria-label="Breadcrumb"] a[href="'.$parent.'"]';

    $page->assertSeeIn($parentCrumb, 'Acme workspace')
        ->assertScript(<<<'JS'
        () => {
            const nav = document.querySelector('nav[aria-label="Breadcrumb"]');
            const items = [...nav.querySelectorAll('li')].filter((item) => item.offsetWidth > 0);
            const link = items[0].querySelector('a');
            const box = link.getBoundingClientRect();
            // The header clips the breadcrumb: measure the part that is on screen.
            const clip = nav.parentElement.getBoundingClientRect();
            const visibleWidth = Math.min(box.right, clip.right) - Math.max(box.left, clip.left);

            return items.length === 1
                && link.textContent.trim() === 'Back to Acme workspace'
                && link.querySelector('svg').getBoundingClientRect().width === 16
                && visibleWidth >= 24
                && box.height >= 24;
        }
        JS)
        ->click($parentCrumb)
        ->assertPathIs($parent)
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark'])->with([390, 320]);
