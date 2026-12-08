@props(['prefix'])
<div class="mt-3 flex flex-wrap gap-2">
    <button type="button" x-on:click="start" x-bind:disabled="busy || scanning || starting" class="patient-button bg-brand-blue">Start Scanner</button>
    <button type="button" x-show="scanning || starting" x-on:click="stop" class="patient-button">Stop Scanner</button>
</div>
<div x-show="cameras.length > 1" x-cloak class="mt-3">
    <label for="{{ $prefix }}-qr-camera" class="patient-label">Camera</label>
    <select id="{{ $prefix }}-qr-camera" x-model="selectedCamera" x-on:change="changeCamera" x-bind:disabled="busy" class="patient-input w-full">
        <option value="">Prefer rear camera</option>
        <template x-for="camera in cameras" x-bind:key="camera.id"><option x-bind:value="camera.id" x-text="camera.label"></option></template>
    </select>
</div>
<p class="mt-3 text-xs text-muted">Position the patient QR inside the frame in good light and hold the card steady. Move it closer if it is not detected. Camera access requires HTTPS and your permission.</p>
<div wire:ignore x-show="scanning" x-cloak class="relative mt-3 overflow-hidden rounded-lg bg-black">
    <video x-ref="video" muted playsinline class="max-h-64 w-full" aria-label="QR camera preview"></video>
    <div aria-hidden="true" class="pointer-events-none absolute inset-0 flex items-center justify-center"><div class="h-40 w-40 rounded-xl border-2 border-brand-pink"></div></div>
</div>
<label for="{{ $prefix }}-qr-payload" class="patient-label mt-3">QR reader input</label>
<input id="{{ $prefix }}-qr-payload" x-ref="payload" x-model="payload" x-on:keydown.enter.prevent="submit()" x-bind:disabled="busy" autocomplete="off" maxlength="128" class="patient-input w-full" placeholder="Scan the card using a QR reader, then press Enter">
<p role="alert" x-show="cameraError" x-cloak x-text="cameraError" class="mt-2 text-sm text-red-700"></p>
