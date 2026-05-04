jQuery(document).ready(function($){
    var isSubmitting = false;
    var isFromPayment = false;

    function openModal() {
        $('#credit-modal-overlay').addClass('is-open').attr('aria-hidden', 'false');
    }
    function closeModal() {
        $('#credit-modal-overlay').removeClass('is-open').attr('aria-hidden', 'true');
    }

    // بستن با کلیک روی پس‌زمینه یا دکمه ضربدر
    $('#credit-modal-overlay').on('click', function(e) {
        if (e.target === this) closeModal();
    });
    $(document).on('click', '.credit-modal-close', closeModal);

    if (typeof from_payment !== 'undefined' && from_payment === 'yes') {
        isFromPayment = true;
        setTimeout(function() { showStep1(); }, 1000);
    }

    $('#open-credit-modal').on('click', function(){
        if (isFromPayment) {
            showStep1();
            isFromPayment = false;
            return;
        }
        $.ajax({
            url: credit_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'check_verification_status',
                nonce: credit_ajax.nonce
            },
            success: function(response){
                if(response.success && response.data.can_proceed){
                    showStep1();
                } else {
                    window.location.href = credit_ajax.account_page + '?action=verify_credit';
                }
            }
        });
    });

    function getStepIndicator(activeStep) {
        var steps = [];
        for (var i = 1; i <= 3; i++) {
            var dotClass = 'credit-step-dot';
            if (i < activeStep) dotClass += ' done';
            else if (i === activeStep) dotClass += ' active';
            steps.push('<span class="' + dotClass + '">' + (i < activeStep ? '' : i) + '</span>');
            if (i < 3) {
                steps.push('<span class="credit-step-line' + (i < activeStep ? ' done' : '') + '"></span>');
            }
        }
        return '<div class="credit-steps">' + steps.join('') + '</div>';
    }

    function showStep1() {
        $('#credit-modal-content').html(`
            ${getStepIndicator(1)}
            <h4>تأیید شماره موبایل</h4>
            <input type="text" id="phone" placeholder="شماره موبایل (مثال: 09123456789)">
            <button id="send-otp-btn" class="button">ارسال کد تایید</button>
            <div class="credit-result-msg"></div>
        `);
        openModal();
    }

    $(document).on('click', '#send-otp-btn', function(){
        if(isSubmitting) return;
        
        var phone = $('#phone').val().trim();
        
        if(!validatePhone(phone)){
            showMessage('شماره موبایل معتبر نیست', 'error');
            return;
        }
        
        isSubmitting = true;
        $('#send-otp-btn').prop('disabled', true);
        showMessage('در حال ارسال کد...', 'info');
        
        $.ajax({
            url: credit_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'send_otp_code',
                phone: phone,
                nonce: credit_ajax.nonce
            },
            success: function(response){
                if(response.success){
                    showMessage('کد تایید ارسال شد', 'success');
                    showStep2(phone);
                } else {
                    showMessage(response.data, 'error');
                    resetButton();
                }
            },
            error: function(){
                showMessage('خطا در ارتباط با سرور', 'error');
                resetButton();
            }
        });
    });

    $(document).on('click', '#verify-otp-btn', function(){
        var otp = $('#otp-code').val().trim();
        
        if(otp === '' || otp.length !== 5 || !/^\d+$/.test(otp)){
            showMessage('کد ۵ رقمی را وارد کنید', 'error');
            return;
        }
        
        showMessage('در حال بررسی...', 'info');
        
        $.ajax({
            url: credit_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'verify_otp_code',
                otp_code: otp,
                nonce: credit_ajax.nonce
            },
            success: function(response){
                if(response.success){
                    showMessage('✓ شماره تأیید شد', 'success');
                    showStep3();
                } else {
                    showMessage(response.data, 'error');
                }
            },
            error: function(){
                showMessage('خطا در ارتباط با سرور', 'error');
            }
        });
    });

    $(document).on('click', '#submit-verification', function(){
        var national_code = $('#national_code').val().trim();
        
        if(national_code === ''){
            showMessage('کد ملی را وارد کنید', 'error');
            return;
        }
        
        if(!validateNationalCode(national_code)){
            showMessage('کد ملی معتبر نیست', 'error');
            return;
        }
        
        showMessage('در حال اعتبارسنجی...', 'info');
        
        $.ajax({
            url: credit_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'credit_verification',
                national_code: national_code,
                nonce: credit_ajax.nonce
            },
            success: function(response){
                if(response.success){
                    showMessage(response.data, 'success');
                    setTimeout(function(){
                        location.reload();
                    }, 2000);
                } else {
                    showMessage(response.data, 'error');
                }
            },
            error: function(){
                showMessage('خطا در ارتباط با سرور', 'error');
            }
        });
    });

    $(document).on('click', '#back-to-step1', function(){
        showStep1();
    });

    function showStep2(phone) {
        $('#credit-modal-content').html(`
            ${getStepIndicator(2)}
            <h4>وارد کردن کد تایید</h4>
            <p style="background:#f0f0f0; padding:8px;">شماره: ${phone}</p>
            <input type="text" id="otp-code" placeholder="کد ۵ رقمی" maxlength="5" style="text-align:center; font-size:18px;">
            <div class="credit-modal-buttons-row">
                <button id="verify-otp-btn" class="button button-primary">تایید کد</button>
                <button id="back-to-step1" class="button">بازگشت</button>
            </div>
            <div class="credit-result-msg"></div>
        `);
    }
    
    function showStep3() {
        $('#credit-modal-content').html(`
            ${getStepIndicator(3)}
            <h4>وارد کردن کد ملی</h4>
            <input type="text" id="national_code" placeholder="کد ملی (۱۰ رقم)" maxlength="10">
            <button id="submit-verification" class="button button-primary">ثبت نهایی و دریافت اعتبار</button>
            <div class="credit-result-msg"></div>
        `);
    }
    
    function resetButton() {
        isSubmitting = false;
        $('#send-otp-btn').prop('disabled', false);
    }
    
    function validatePhone(phone) {
        return /^09[0-9]{9}$/.test(phone);
    }
    
    function validateNationalCode(code) {
        if(!/^\d{10}$/.test(code)) return false;
        
        var check = parseInt(code[9]);
        var sum = 0;
        for(var i = 0; i < 9; i++) {
            sum += parseInt(code[i]) * (10 - i);
        }
        var mod = sum % 11;
        return (mod < 2 && check === mod) || (mod >= 2 && check === (11 - mod));
    }
    
    function showMessage(text, type) {
        var colors = {success: 'green', error: 'red', info: 'blue'};
        $('.credit-modal-box .credit-result-msg').html('<span style="color:' + colors[type] + '">' + text + '</span>');
    }
});