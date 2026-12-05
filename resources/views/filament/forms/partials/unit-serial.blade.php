{{--
    The footer of a unit bag, for an Alpine `card` of the unit list: the short serial number with the whole one in a tooltip,
    a link that opens the unit in a new tab when the card has a url, plain text when it has none (a unit another facility's
    courier still carries), and the batch the unit is in, when the card says one.
--}}
<a class="font-mono underline hover:text-primary-600" :href="card.url" target="_blank" rel="noopener" x-show="card.url" x-cloak
    x-text="card.short" x-tooltip="{ content: String(card.serial), theme: $store.theme }"></a>
<span class="font-mono" x-show="!card.url" x-text="card.short" x-tooltip="{ content: String(card.serial), theme: $store.theme }"></span>
<span x-show="card.batch" x-cloak> · Batch
    <a class="font-mono underline hover:text-primary-600" :href="card.batchUrl" target="_blank" rel="noopener" x-show="card.batchUrl" x-text="card.batch"></a><span class="font-mono" x-show="!card.batchUrl" x-text="card.batch"></span></span>
