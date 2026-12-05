<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="referrer" content="no-referrer">
    <title>Update Profile | {{ $hostel->hostel_name }}</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body {
            background: linear-gradient(135deg, #0a1e3f, #1a3a6b);
            min-height: 100vh;
            display: grid;
            place-items: center;
            padding: 16px
        }

        .shell {
            max-width: 480px;
            width: 100%;
            border-radius: 22px;
            overflow: hidden
        }

        .head {
            background: #0a1e3f;
            color: white;
            text-align: center;
            padding: 28px
        }

        .gold {
            color: #e5bd55
        }

        .btn-primary {
            background: #0a1e3f;
            border-color: #0a1e3f
        }

        .photo {
            width: 120px;
            height: 120px;
            object-fit: cover;
            border-radius: 50%;
            border: 3px solid #c5a028
        }
    </style>
</head>

<body>
    <main class="card shell shadow-lg border-0">
        <header class="head">
            <div class="gold fw-bold">RESIDENT SERVICES</div>
            <h1 class="h4 mt-2">{{ $hostel->hostel_name }}</h1>
            <p class="mb-0">Update your profile photo</p>
        </header>
        <section class="p-4">
            <div id="notice" role="alert" class="alert d-none"></div>
            <form id="lookup"><label for="phone" class="form-label">Registered mobile number</label><input
                    id="phone" name="phone" type="tel" class="form-control form-control-lg" required
                    autocomplete="tel" maxlength="20"><button class="btn btn-primary w-100 mt-3">Find resident</button>
            </form>
            <form id="emailForm" class="d-none mt-3">
                <p id="emailStatus"></p><input type="hidden" name="action" id="action">
                <div id="emailFields" class="d-none"><label for="email">New email address</label><input
                        type="email" name="email" id="email" class="form-control" maxlength="255" disabled>
                </div><button id="sendOtp" class="btn btn-primary w-100 mt-3">Send OTP</button><button type="button"
                    id="changeEmail" class="btn btn-outline-primary w-100 mt-2">Update Email</button>
            </form>
            <form id="verify" class="d-none mt-3"><label for="otp" class="form-label">Email verification
                    code</label><input id="otp" name="otp" class="form-control" inputmode="numeric"
                    autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required><button
                    class="btn btn-primary w-100 mt-3">Verify</button><button type="button" id="resend"
                    class="btn btn-outline-primary w-100 mt-2">Resend OTP</button></form>
            <form id="upload" class="d-none text-center" enctype="multipart/form-data"><img id="preview"
                    class="photo d-none mb-3" alt="Profile preview">
                <h2 id="name" class="h5"></h2>
                <p id="room" class="text-secondary"></p>
                <div class="border rounded-3 p-3 text-start"><label for="photo" class="form-label fw-semibold">Choose
                        your profile photo</label><input id="photo" name="profile_image" type="file"
                        class="form-control" accept="image/jpeg,image/png,image/webp" required><small
                        class="text-secondary">Camera or gallery · JPG, PNG, WEBP · up to 10 MB. Automatically
                        compressed.</small></div><button class="btn btn-primary w-100 mt-3">Save profile photo</button>
            </form>
            <p class="small text-secondary text-center mt-4 mb-0">Your existing photo stays until you save a
                replacement. New or changed email is saved only after OTP verification.</p><a href=""
                class="d-block text-center mt-3">Start again</a>
        </section>
    </main>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script>
        const urls = {
            lookup: @json(route('public.self-profile.lookup', $encodedHostelId)),
            send: @json(route('public.self-profile.send', $encodedHostelId)),
            verify: @json(route('public.self-profile.verify', $encodedHostelId)),
            upload: @json(route('public.self-profile.update', $encodedHostelId))
        };
        $.ajaxSetup({
            headers: {
                Accept: 'application/json'
            },
            beforeSend(xhr) {
                xhr.setRequestHeader('X-CSRF-TOKEN', $('meta[name="csrf-token"]').attr('content'));
            }
        });
        let busy = false,
            retryUntil = 0,
            timer, previewUrl;

        function notice(msg, ok) {
            $('#notice').removeClass('d-none alert-danger alert-success').addClass(ok ? 'alert-success' : 'alert-danger')
                .text(msg);
        }

        function buttons() {
            $('form button').prop('disabled', busy);
            if (retryUntil > Date.now()) $('#sendOtp,#changeEmail,#resend').prop('disabled', true);
            if ($('#upload').data('saved')) $('#upload button').prop('disabled', true);
        }

        function cooldown(seconds) {
            retryUntil = Date.now() + seconds * 1000;
            clearInterval(timer);
            const tick = () => {
                const left = Math.max(0, Math.ceil((retryUntil - Date.now()) / 1000));
                $('#resend').text(left ? 'Resend OTP (' + left + 's)' : 'Resend OTP');
                buttons();
                if (!left) clearInterval(timer);
            };
            tick();
            timer = setInterval(tick, 1000);
        }

        function send(form, url, done) {
            if (busy) return;
            busy = true;
            buttons();
            $('#notice').addClass('d-none');
            $.ajax({
                url,
                method: 'POST',
                data: new FormData(form),
                processData: false,
                contentType: false,
                timeout: 60000
            }).done(r => {
                if (r.csrf_token) $('meta[name="csrf-token"]').attr('content', r.csrf_token);
                done(r);
            }).fail(x => {
                const r = x.responseJSON || {};
                if (x.status === 419) {
                    notice('Session expired. Select Start again and verify your email again.', false);
                } else if (x.status === 429) {
                    const seconds = Math.max(1, Number(x.getResponseHeader('Retry-After') || r.retry_after) || 60);
                    if (url === urls.send) cooldown(seconds);
                    notice('Too many attempts. Please retry after ' + seconds + ' seconds.', false);
                } else if (x.status === 413) {
                    notice('Photo too large. Choose a smaller image.', false);
                } else {
                    notice(Object.values(r.errors || {}).flat().join(' ') || r.message ||
                        'Request failed. Please try again.', false);
                }
            }).always(() => {
                busy = false;
                buttons();
            });
        }

        function mode(action) {
            $('#action').val(action);
            const add = action === 'add',
                fresh = action === 'new',
                needsEmail = add || fresh;
            $('#emailFields').toggleClass('d-none', !needsEmail);
            $('#email').prop('disabled', !needsEmail).prop('required', needsEmail);
            $('#changeEmail').toggleClass('d-none', action !== 'existing');
            $('#sendOtp').text(add ? 'Add Email & Send OTP' : fresh ? 'Update Email & Send OTP' : 'Send OTP');
            $('#emailStatus').text(add ? 'Email not registered. Enter your email.' : fresh ? 'Enter your new email' :
                'Registered email available');
            $('#emailForm').removeClass('d-none');
        }
        $('#lookup').on('submit', function(e) {
            e.preventDefault();
            send(this, urls.lookup, r => {
                $('#lookup').addClass('d-none');
                mode(r.has_email ? 'existing' : 'add');
            });
        });
        $('#changeEmail').on('click', function() {
            if (busy || retryUntil > Date.now()) return;
            $('#action').val('change');
            $('#emailForm').trigger('submit');
        });
        $('#emailForm').on('submit', function(e) {
            e.preventDefault();
            if (retryUntil > Date.now() || !this.reportValidity()) return;
            send(this, urls.send, r => {
                notice(r.message, true);
                $('#emailForm').addClass('d-none');
                $('#verify').removeClass('d-none');
                $('#otp').val('').trigger('focus');
                cooldown(30);
            });
        });
        $('#resend').on('click', function() {
            if (!busy && retryUntil <= Date.now()) $('#emailForm').trigger('submit');
        });

        function showProfile(r) {
            $('#lookup,#emailForm,#verify,#notice').addClass('d-none');
            $('#upload').removeClass('d-none');
            $('#name').text(r.name);
            $('#room').text('Room ' + (r.room || '—') + ' · Bed ' + (r.bed || '—'));
            if (r.photo) $('#preview').attr('src', r.photo).removeClass('d-none');
        }
        $('#verify').on('submit', function(e) {
            e.preventDefault();
            send(this, urls.verify, r => {
                if (r.change_email) {
                    $('#verify').addClass('d-none');
                    $('#otp').val('');
                    mode('new');
                    notice('Existing email verified. Enter your new email.', true);
                } else showProfile(r);
            });
        });
        $('#photo').on('change', function() {
            if (previewUrl) URL.revokeObjectURL(previewUrl);
            if (this.files[0]) {
                if (this.files[0].size > 10 * 1024 * 1024) {
                    this.value = '';
                    notice('Choose a photo up to 10 MB.', false);
                    return;
                }
                previewUrl = URL.createObjectURL(this.files[0]);
                $('#preview').attr('src', previewUrl).removeClass('d-none');
            }
        });
        $('#upload').on('submit', function(e) {
            e.preventDefault();
            send(this, urls.upload, r => {
                notice(r.message, true);
                if (previewUrl) URL.revokeObjectURL(previewUrl);
                $('#preview').attr('src', r.photo).removeClass('d-none');
                $('#photo').prop('disabled', true);
                $('#upload').data('saved', true);
            });
        });
    </script>
</body>

</html>
