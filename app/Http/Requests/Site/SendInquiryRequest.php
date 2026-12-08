<?php

namespace App\Http\Requests\Site;

use App\Http\Controllers\Site\ContactController;
use App\Inquiries\InquiryText;
use App\Inquiries\ReceiveInquiry;
use App\Site\PublicCatalog;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What the public Contact form sends: a name, an email address and a
 * message, all plain text with firm limits. Anyone may send it while the
 * Contact page is on the site; the stamp and the limits on how many
 * messages are taken are for App\Inquiries\ReceiveInquiry.
 *
 * The email address becomes the Reply-To of the email to the studio. The
 * RFC's grammar and PHP's filter both allow more than that should carry (a
 * quoted part may hold a comma and a second "@"; a host may be a network
 * address in brackets), so the address must also have the plain shape of
 * InquiryText::isPlainEmailAddress(), which allows none of those.
 */
class SendInquiryRequest extends FormRequest
{
    /**
     * While the Contact page is off the site there is no form: whatever is
     * sent is "not found", exactly as the page itself is, before anything
     * is checked or counted (D-146). Otherwise anyone may send, within a
     * generous number of posts an hour from one network address.
     */
    public function authorize(PublicCatalog $catalog): bool
    {
        if ($catalog->page('contact') === null) {
            throw new NotFoundHttpException;
        }

        try {
            ReceiveInquiry::countPost($this->ip());
        } catch (ValidationException $refused) {
            throw $refused->redirectTo($this->getRedirectUrl());
        }

        return true;
    }

    protected function prepareForValidation(): void
    {
        $name = $this->input('name');
        $email = $this->input('email');
        $message = $this->input('message');

        $this->merge([
            'name' => is_string($name) ? InquiryText::name($name) : $name,
            'email' => is_string($email) ? trim($email) : $email,
            'message' => is_string($message) ? InquiryText::message($message) : $message,
        ]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:'.InquiryText::NAME_MAX],
            'email' => ['required', 'string', 'max:'.InquiryText::EMAIL_MAX, 'email:rfc,filter', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! InquiryText::isPlainEmailAddress($value)) {
                    $fail('That doesn’t look like an email address. It should look like name@example.com.');
                }
            }],
            'message' => ['required', 'string', 'max:'.InquiryText::MESSAGE_MAX, function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && InquiryText::links($value) > InquiryText::LINKS_MAX) {
                    $fail('Please include no more than '.InquiryText::LINKS_MAX.' web addresses in your message.');
                }
            }],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Please tell us your name.',
            'name.string' => 'Please tell us your name.',
            'name.max' => 'Your name can be up to :max characters.',
            'email.required' => 'Please give your email address, so you can be answered.',
            'email.string' => 'Please give your email address, so you can be answered.',
            'email.email' => 'That doesn’t look like an email address. It should look like name@example.com.',
            'email.max' => 'That email address is too long.',
            'message.required' => 'Please write your message.',
            'message.string' => 'Please write your message.',
            'message.max' => 'Your message can be up to :max characters.',
        ];
    }

    /**
     * A refused form goes back to the Contact page it came from.
     */
    protected function getRedirectUrl(): string
    {
        return ContactController::address(ContactController::pieceAddress($this->input('piece')), ContactController::preview($this));
    }

    /**
     * @return array{name: string, email: string, message: string}
     */
    public function fields(): array
    {
        /** @var array{name: string, email: string, message: string} $fields */
        $fields = $this->safe()->only(['name', 'email', 'message']);

        return $fields;
    }
}
