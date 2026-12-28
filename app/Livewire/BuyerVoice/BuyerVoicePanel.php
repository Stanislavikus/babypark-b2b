<?php

namespace App\Livewire\BuyerVoice;

use App\Enums\LocalizedProductField;
use App\Models\Product;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\BuyerVoice\BuyerVoiceDecisions;
use App\Services\Ai\BuyerVoice\BuyerVoiceReport;
use App\Services\Ai\BuyerVoice\BuyerVoiceTexts;
use App\Services\Ai\BuyerVoice\BuyerVoiceTrial;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Workspace\WorkspaceContext;
use App\Support\Workspace\WorkspacePermissions;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** The common part of the two panels of the card: language, rights and putting the prepared text into the card. */
abstract class BuyerVoicePanel extends Component
{
    #[Locked]
    public int $productId;

    public string $language = '';

    /** Key of the statement or question that is open. */
    public string $open = '';

    /** Key of the one being changed. */
    public string $editing = '';

    abstract protected static function field(): LocalizedProductField;

    public function mount(int $productId): void
    {
        $this->productId = $productId;
        $this->product();
        $this->language = $this->report()->languages[0];
    }

    public function choose(string $language): void
    {
        abort_unless(in_array($language, $this->report()->languages, true), 404);
        $this->language = $language;
        $this->editing = '';
    }

    public function toggle(string $key): void
    {
        $this->open = $this->open === $key ? '' : $key;
        $this->editing = '';
    }

    public function stop(): void
    {
        $this->editing = '';
        $this->resetErrorBag();
    }

    /** Puts the prepared text into the card, also in place of a text a person has written before. */
    public function accept(): void
    {
        app(BuyerVoiceTexts::class)->accept(self::workspace(), $this->product()->id, static::field(), $this->user(), replaces: true);
        $this->changed(__('buyer_voice.panel.accepted'));
    }

    /** A decision about a topic holds for every product now and later. */
    public function hideTopic(string $subject): void
    {
        $this->product();
        abort_unless(in_array($subject, $this->topics(), true), 404);
        app(BuyerVoiceDecisions::class)->hideTopic(self::workspace(), BuyerVoiceTexts::processOf(static::field()), $subject, true, $this->user());
        $this->follow(__('buyer_voice.trial.notifications.decided'));
    }

    /** @return list<string> subjects of decisions this product may ask about */
    abstract protected function topics(): array;

    /** A text that is in the card already follows the decision at once; without one nothing is written. */
    protected function follow(string $message): void
    {
        $this->editing = '';
        $isWritten = $this->report()->state(static::field()) === 'other';
        if ($isWritten || BuyerVoiceTrial::isAutomatic(self::workspace(), BuyerVoiceTexts::processOf(static::field()))) {
            app(BuyerVoiceTexts::class)->accept(self::workspace(), $this->product()->id, static::field(), $this->user());
        }
        $this->changed($message);
    }

    protected function changed(string $message): void
    {
        $this->editing = '';
        $this->dispatch('buyer-voice-changed');
        Notification::make()->success()->title($message)->send();
    }

    protected function report(): BuyerVoiceReport
    {
        return BuyerVoiceReport::of(self::workspace(), $this->productId);
    }

    /** The product, only for a person who may change products of this shop. */
    protected function product(): Product
    {
        abort_unless(app(WorkspaceAuthorization::class)->allows($this->user(), self::workspace(), WorkspacePermissions::MANAGE_PRODUCTS), 403);

        return Product::query()->where('workspace_id', self::workspace()->id)->findOrFail($this->productId);
    }

    protected function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    protected static function workspace(): Workspace
    {
        return app(WorkspaceContext::class)->current();
    }
}
