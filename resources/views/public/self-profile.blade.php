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
            <div class="gold fs-6 fw-bold">RESIDENT SERVICES</div>
            <h1 class="h4 mt-2">{{ $hostel->hostel_name }}</h1>
            <p class="mb-0">Update your profile photo</p>
        </header>
        <section class="p-4">
            <div id="notice" role="alert" class="alert d-none">
            </div>
            <form id="lookup">
                <label class="form-label" for="phone">Registered mobile number</label>
                <input class="form-control form-control-lg" id="phone" name="phone" type="tel" required
                    autocomplete="tel" maxlength="20">
                <button class="btn btn-primary w-100 mt-3">Find resident</button>
            </form>
            <form id="emailForm" class="d-none mt-3">
                <p id="emailStatus">
                </p>
                <input type="hidden" name="action" id="action">
                <div id="emailFields" class="d-none">
                    <label for="email">New email address</label>
                    <input type="email" name="email" id="email" class="form-control" autocomplete="email"
                        maxlength="255" placeholder="Enter your email address" disabled>
                </div>
                <button id="sendOtp" class="btn btn-primary w-100 mt-3">Send OTP</button>
                <button type="button" id="changeEmail" class="btn btn-outline-primary w-100 mt-2 d-none">Update
                    Email</button>
            </form>
            <form id="verify" class="d-none mt-3">
                <label for="otp" class="form-label">Email verification code</label>
                <input id="otp" name="otp" class="form-control" inputmode="numeric"
                    autocomplete="one-time-code" pattern="[0-9]{6}" required>
                <button class="btn btn-primary w-100 mt-3">Verify</button>
            </form>
            <form id="upload" class="d-none text-center" enctype="multipart/form-data">
                <img id="preview" class="photo d-none mb-3" alt="Profile preview">
                <h2 id="name" class="h5">
                </h2>
                <p id="room" class="text-secondary">
                </p>
                <div class="border rounded-3 p-3 text-start">
                    <label for="photo" class="form-label fw-semibold">Choose your profile photo</label>
                    <input id="photo" name="profile_image" type="file" class="form-control"
                        accept="image/jpeg,image/png,image/webp" required>
                    <small class="text-secondary">Camera or gallery · JPG, PNG, WEBP · up to 10 MB. Automatically
                        compressed.</small>
                </div>
                <button class="btn btn-primary w-100 mt-3">Save profile photo</button>
            </form>
            <p class="small text-secondary text-center mt-4 mb-0">New or changed email is saved only after OTP
                verification. Your existing photo stays until you save a replacement.</p>
            <a href="" class="d-block text-center mt-3">Start again</a>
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
                'X-CSRF-TOKEN': $('meta[name=csrf-token]').attr('content'),
                'Accept': 'application/json'
            }
        });

        function notice(msg, ok) {
            $('#notice').removeClass('d-none alert-danger alert-success').addClass(ok ? 'alert-success' : 'alert-danger')
                .text(msg);
        }

        function send(form, url, done) {
            const btn = $(form).find('button');
            btn.prop('disabled', true);
            $.ajax({
                    url: url,
                    method: 'POST',
                    data: new FormData(form),
                    processData: false,
                    contentType: false
                }).done(done).fail(x => notice(x.responseJSON?.message || 'Request failed. Please try again.', false))
                .always(() => btn.prop('disabled', false));
        }

        function mode(action) {
            $('#action').val(action);
            const add = action === 'add',
                fresh = action === 'new';
            $('#emailFields').toggleClass('d-none', !(add || fresh));
            $('#email').prop('disabled', !(add || fresh)).prop('required', add || fresh);
            $('#changeEmail').toggleClass('d-none', action !== 'existing');
            $('#sendOtp').text(add ? 'Add Email & Send OTP' : fresh ? 'Update Email & Send OTP' : 'Send OTP');
            $('#emailStatus').text(add ? 'Email not registered' : fresh ? 'Enter your new email' :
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
            $('#action').val('change');
            $('#emailForm').trigger('submit');
        });
        $('#emailForm').on('submit', function(e) {
            e.preventDefault();
            send(this, urls.send, r => {
                notice(r.message, true);
                $('#emailForm').addClass('d-none');
                $('#verify').removeClass('d-none');
            });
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
        let previewUrl;
        $('#photo').on('change', function() {
            if (previewUrl) URL.revokeObjectURL(previewUrl);
            if (this.files[0]) {
                previewUrl = URL.createObjectURL(this.files[0]);
                $('#preview').attr('src', previewUrl).removeClass('d-none');
            }
        });
        $('#upload').on('submit', function(e) {
            e.preventDefault();
            send(this, urls.upload, r => {
                notice(r.message, true);
                $('#preview').attr('src', r.photo).removeClass('d-none');
                $('#photo').prop('disabled', true);
                $('#upload button').remove();
            });
        });
    </script>
</body>

</html>
