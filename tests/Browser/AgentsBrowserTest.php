<?php

declare(strict_types=1);

use App\Enums\PrincipalTypeEnum;
use App\Models\Organisation;

require_once __DIR__.'/BrowserSeedHelpers.php';

it('validates the agent organisation and restores defaults on cancel', function (string $mode): void {
    $this->actingAs(instanceAdmin());
    $organisation = Organisation::factory()->create(['name' => 'Blue Organisation']);
    $page = visitA11y(route('admin.agents.index', absolute: false), $mode);
    $browserPage = $page->page();
    $open = $browserPage->getByRole('button', ['name' => 'Create agent', 'exact' => true]);
    $open->click();

    $dialog = $browserPage->getByRole('dialog', ['name' => 'Create agent']);
    $name = $dialog->locator('#agent-name');
    $type = $dialog->locator('#agent-type');
    $organisationPicker = $dialog->locator('#agent-organisation');
    $organisationInput = $dialog->locator('input[name="organisation_id"]');

    $name->fill('Abandoned agent');
    $dialog->getByRole('button', ['name' => 'Create agent', 'exact' => true])->click();
    $dialog->locator('#agent-organisation:focus')->waitFor();
    expect($organisationPicker->getAttribute('aria-required'))->toBe('true');

    $organisationPicker->click();
    expect($browserPage->getByRole('option', ['name' => 'Choose an organisation', 'exact' => true])->count())->toBe(0);
    $browserPage->getByRole('combobox', ['name' => 'Search', 'exact' => true])->fill('Blue');
    $browserPage->getByRole('option', ['name' => 'Blue Organisation', 'exact' => true])->click();

    $type->click();
    $browserPage->getByRole('option', ['name' => 'Service', 'exact' => true])->click();
    expect($organisationInput->inputValue())->toBe((string) $organisation->getKey())
        ->and($dialog->locator('select[name="type"]')->inputValue())->toBe(PrincipalTypeEnum::Service->value);

    $dialog->getByRole('button', ['name' => 'Cancel', 'exact' => true])->click();
    $dialog->waitFor(['state' => 'hidden']);
    $open->click();

    expect($name->inputValue())->toBe('')
        ->and($organisationInput->inputValue())->toBe('')
        ->and($dialog->locator('select[name="type"]')->inputValue())->toBe(PrincipalTypeEnum::Agent->value);
    $page->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
