@props(['sex' => null])
@php($avatarSex = strtolower(trim((string) $sex)))
<span {{ $attributes->class(['inline-block shrink-0 overflow-hidden rounded-full']) }} data-patient-avatar="{{ in_array($avatarSex, ['male', 'female'], true) ? $avatarSex : 'neutral' }}" aria-hidden="true">
                <svg class="h-full w-full" viewBox="0 0 100 100" fill="none">
                    @if ($avatarSex === 'female')
                        <circle cx="50" cy="50" r="50" fill="#fbd0cd"/>
                        <path d="M25 36C22 13 40 8 52 11c21-3 28 13 26 29 0 10 13 18 3 29H20C9 58 24 49 25 36Z" fill="#704848"/>
                        <path d="M34 55h32l10 23H24l10-23Z" fill="#422626"/>
                        <path d="M42 56h16v18H42z" fill="#ffb985"/>
                        <path d="M43 57h15v9c-7 2-12-2-15-4v-5Z" fill="#ec946b"/>
                        <path d="M10 83c8-12 22-15 32-16 3 9 13 13 17 0 13 2 27 8 32 16a50 50 0 0 1-81 0Z" fill="#ee7b87"/>
                        <ellipse cx="50" cy="41" rx="19" ry="24" fill="#ffbc8c"/>
                        <ellipse cx="31" cy="42" rx="4" ry="7" fill="#ffbc8c"/><ellipse cx="69" cy="42" rx="4" ry="7" fill="#ffbc8c"/>
                        <path d="M29 40c-5-24 10-29 23-29 15 0 24 10 19 29-7-9-8-18-9-20-4 9-9 14-21 18l5-8c-4 6-9 9-17 10Z" fill="#704848"/>
                    @elseif ($avatarSex === 'male')
                        <circle cx="50" cy="50" r="50" fill="#f7e4d3"/>
                        <path d="M6 80c10-8 24-13 36-15h16c14 3 27 8 36 15a50 50 0 0 1-88 0Z" fill="#263e68"/>
                        <path d="m41 53-1 15 10 13 10-13-1-15H41Z" fill="#fbc6a3"/>
                        <path d="m41 54 18-1 1 12c-7 0-14-3-19-7v-4Z" fill="#c77572"/>
                        <path d="m39 65 11 16-14-8-1 13-2-18 6-3Zm22 0L50 81l14-8 1 13 2-18-6-3Z" fill="white"/>
                        <path d="M50 81v19" stroke="#d3d7df" stroke-width="1"/>
                        <ellipse cx="50" cy="38" rx="17" ry="23" fill="#fbc6a3"/>
                        <ellipse cx="33" cy="40" rx="4" ry="6" fill="#fbc6a3"/><ellipse cx="67" cy="40" rx="4" ry="6" fill="#fbc6a3"/>
                        <path d="M33 36c-4-11-4-21 7-24 8-3 7 0 12-3 13-8 17 8 23 6 1 8-1 14-5 21-2-9 0-8-6-7-10 1-16-5-21-9-5-3-9 4-10 16Z" fill="#121819"/>
                    @else
                        <circle cx="50" cy="50" r="50" fill="#eef0f5"/><circle cx="50" cy="36" r="17" fill="#9aa7bb"/><path d="M17 91V80c0-18 15-25 33-25s33 7 33 25v11" fill="#9aa7bb"/>
                    @endif
                </svg>
            </span>
