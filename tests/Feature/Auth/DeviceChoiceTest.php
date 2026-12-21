<?php

use App\Enums\Role;
use Database\Factories\UserFactory;

test('T63: ブラウザのパスワード管理からログインを補完できる', function (): void {
    $this->get(route('login'))->assertOk()
        ->assertSeeHtml('autocomplete="username"')
        ->assertSeeHtml('autocomplete="current-password"')
        ->assertSee('次からすぐに開くには');
});

test('T63: 保持しないときは秘密の質問でも端末を覚える選択を外す', function (bool $remember): void {
    ['user' => $user] = createCompanyWithMember(Role::Editor);
    $this->post(route('login.store'), ['email' => $user->email, 'password' => UserFactory::DEV_PASSWORD, 'remember' => $remember])
        ->assertRedirect(route('security-question.show'));
    $html = $this->get(route('security-question.show'))->assertOk()->getContent();
    expect(preg_match('/<ui-checkbox[^>]*checked[^>]*name="trust_device"|<ui-checkbox[^>]*name="trust_device"[^>]*checked/s', (string) $html))->toBe((int) $remember);
    $this->post(route('security-question.store'), ['answer' => '入力ミス'])->assertSessionHasErrors('answer')->assertSessionMissing('_old_input.answer');
    $this->get(route('security-question.show'))->assertDontSee('入力ミス')->assertDontSeeHtml('checked="checked"');
    $this->assertGuest();
})->with([true, false]);
