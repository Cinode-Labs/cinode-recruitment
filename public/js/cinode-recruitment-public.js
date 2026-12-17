var $ = jQuery.noConflict();

jQuery(document).ready(function ($) {

  // File name display – scoped to the form that owns the file input.
  // Uses event delegation so it works even when forms are added dynamically.
  $(document).on('change', '.cinode-form input.file-upload', function () {
    var files = this.files;
    var fileName = files && files[0] ? files[0].name : '';
    $(this).closest('.cinode-form').find('.file-name').text(fileName);
  });

  $('.cinode-form').submit(function (event) {
    event.preventDefault();
    var currentForm = $(this);

    // Routing IDs, groups and other settings are in the signed form config
    // (data-cinode-config) and are read on the server. Only what the script
    // itself needs is read here, per form, so several forms can share a page.
    var recipientType = currentForm.attr('data-recipient-type') || 'candidate';
    var cvRequired    = currentForm.attr('data-cv-required') === 'true';

    currentForm.find('.spinner').show();

    // Field references – use name/type attributes so duplicate IDs across
    // multiple shortcode instances on the same page are never an issue.
    var email       = currentForm.find("input[name='email']");
    var first_name  = currentForm.find("input[name='first_name']");
    var last_name   = currentForm.find("input[name='last_name']");
    var phone       = currentForm.find("input[name='phone']");
    var description = currentForm.find("textarea[name='Description']");
    var linkedInUrl = currentForm.find("input[name='LinkedInUrl']");
    var companyAddressSelect = currentForm.find("select[name='companyAddressId'] option:selected");
    var multiplePipeline = currentForm.find("select[name='selectedPipelineId'] option:selected").val();
    var fileInput   = currentForm.find('input.file-upload');
    var file        = fileInput[0].files[0];
    var terms       = currentForm.find("input[name='terms']");
    var availableFrom = currentForm.find("input[name='availableFrom']");
    var gender      = currentForm.find("select[name='gender']");

    // Cinode custom fields. Read by data attribute, never by building a
    // selector from the field name, since names may contain any character.
    var customFieldInputs = currentForm.find('.cinode-custom-field');
    function customFieldValue(el) {
      var value = $(el).val();
      if (Array.isArray(value)) {
        return value.filter(function (v) { return v !== ''; });
      }
      return value === null || value === undefined ? '' : String(value).trim();
    }

    // Min, max, step and length come from the input's own attributes. The
    // pattern is checked the way Cinode does: the whole value must match.
    // A pattern the browser cannot compile is skipped, as Cinode does.
    function customFieldIsValid(el) {
      if (typeof el.checkValidity === 'function' && !el.checkValidity()) {
        return false;
      }
      var pattern = $(el).attr('data-pattern');
      if (!pattern) {
        return true;
      }
      var regex;
      try {
        regex = new RegExp('^(?:' + pattern + ')$', 'u');
      } catch (e) {
        return true;
      }
      return regex.test(customFieldValue(el));
    }

    // Collect subcontractor group IDs (checkboxes or single select).
    var subcontractorGroupIds = [];
    currentForm.find('input[name="subcontractorGroupIds[]"]:checked').each(function () {
      subcontractorGroupIds.push($(this).val());
    });
    var groupSelect = currentForm.find('select[name="subcontractorGroupIds[]"]');
    if (groupSelect.length > 0 && groupSelect.val()) {
      subcontractorGroupIds.push(groupSelect.val());
    }

    var formData = new FormData();
    if (terms[0].checked) {
      currentForm.find('.cinode-terms-validate').hide();
      var errorMessages = validateRequiredInputs();
      if (errorMessages.length === 0) {
        if (file) {
          formData.append('files', file);
        }
        formData.append('firstName', first_name.val());
        formData.append('lastName', last_name.val());
        formData.append('email', email.val());
        formData.append('phone', phone.val());
        formData.append('description', description.val() || '');
        formData.append('linkedInUrl', linkedInUrl.val());
        formData.append('formConfig', currentForm.find('form').attr('data-cinode-config') || '');
        formData.append('captchaResponse', captchaResponse());

        if (customFieldInputs.length > 0) {
          var customFields = {};
          customFieldInputs.each(function () {
            var value = customFieldValue(this);
            if (value.length > 0) {
              customFields[$(this).attr('data-field-name')] = value;
            }
          });
          formData.append('customFields', JSON.stringify(customFields));
        }

        if (recipientType === 'subcontractor') {
          formData.append('gender', gender.length > 0 ? gender.val() : '0');
          subcontractorGroupIds.forEach(function (id) {
            if (id) { formData.append('subcontractorGroupIds[]', id); }
          });
        }

        if (multiplePipeline) {
          formData.append('selectedPipelineId', multiplePipeline);
        }

        if (companyAddressSelect.length === 1) {
          formData.append('companyAddressId', companyAddressSelect.val());
        }

        if (availableFrom.length > 0) {
          formData.append('availableFrom', availableFrom.val());
        }

        submitRequest(formData, currentForm);
      } else {
        currentForm.find('.spinner').hide();
      }
    } else {
      currentForm.find('.cinode-terms-validate').show();
      currentForm.find('.spinner').hide();
    }

    function captchaResponse() {
      var token = "";
      currentForm
        .find('[name="g-recaptcha-response"], [name="h-captcha-response"], [name="cf-turnstile-response"]')
        .each(function () {
          if (!token && $(this).val()) {
            token = $(this).val();
          }
        });
      return token;
    }

    function fileIsValid() {
      if (!file) {
        return true;
      }
      var allowed = (fileInput.attr("accept") || "").toLowerCase().split(",");
      var extension = "." + file.name.split(".").pop().toLowerCase();
      var maxSize = parseInt(fileInput.attr("data-max-size"), 10) || 0;
      return allowed.indexOf(extension) !== -1 && (!maxSize || file.size <= maxSize);
    }

    function validateRequiredInputs() {
      var errorMessage = [];

      var emailReg =
        /^(([^<>()\[\]\\.,;:\s@"]+(\.[^<>()\[\]\\.,;:\s@"]+)*)|(".+"))@((\[[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}])|(([a-zA-Z\-0-9]+\.)+[a-zA-Z]{2,}))$/;

      if (email.val() === '' || !emailReg.test(email.val())) {
        currentForm.find('.cinode-email-required').show();
        errorMessage.push('Applicant email is missing or invalid');
      } else {
        currentForm.find('.cinode-email-required').hide();
      }

      if (first_name.val() === '') {
        errorMessage.push('First Name is missing');
        currentForm.find('.cinode-firstname-required').show();
      } else {
        currentForm.find('.cinode-firstname-required').hide();
      }

      if (last_name.val() === '') {
        errorMessage.push('Last Name is missing');
        currentForm.find('.cinode-lastname-required').show();
      } else {
        currentForm.find('.cinode-lastname-required').hide();
      }

      // CV required validation.
      if (cvRequired && !file) {
        currentForm.find('.cinode-file-required').show();
        errorMessage.push('CV file is required');
      } else {
        currentForm.find('.cinode-file-required').hide();
      }

      if (fileIsValid()) {
        currentForm.find('.cinode-file-invalid').hide();
      } else {
        currentForm.find('.cinode-file-invalid').show();
        errorMessage.push('Invalid file');
      }

      // Gender required for subcontractor mode.
      if (recipientType === 'subcontractor' && gender.length > 0 && (gender.val() === null || gender.val() === '')) {
        currentForm.find('.cinode-gender-required').show();
        errorMessage.push('Gender is required');
      } else {
        currentForm.find('.cinode-gender-required').hide();
      }

      // Custom fields: required in Cinode, and values Cinode would refuse.
      customFieldInputs.each(function () {
        var wrap = $(this).closest('.cinode-custom-field-wrap');
        var label = $(this).attr('data-label') || $(this).attr('data-field-name') || 'Custom field';
        var empty = customFieldValue(this).length === 0;
        wrap.find('.cinode-custom-field-required, .cinode-custom-field-invalid').hide();
        if (empty && $(this).attr('data-required') === 'true') {
          wrap.find('.cinode-custom-field-required').show();
          errorMessage.push(label + ' is required');
        } else if (!empty && !customFieldIsValid(this)) {
          wrap.find('.cinode-custom-field-invalid').show();
          errorMessage.push(label + ' is invalid');
        }
      });

      return errorMessage;
    }

    function resetCaptcha() {
      try {
        if (window.grecaptcha && typeof window.grecaptcha.reset === "function") {
          window.grecaptcha.reset();
        }
      } catch (e) {
        // Invisible/v3 captchas have no widget to reset.
      }
    }

    function showError() {
      currentForm.find(".cinode-error-msg").show(300);
      setTimeout(function () {
        currentForm.find(".cinode-error-msg").fadeOut("fast");
      }, 6000);
      currentForm.find(".spinner").hide();
      resetCaptcha();
    }

    function submitRequest(data, currentForm) {
      currentForm.find('.spinner').show();
      var path = cinode_url.site_url + '/wp-json/cinode/v2/cinode-recruitment';

      $.ajax({
        type: 'POST',
        url: path,
        data: data,
        contentType: false,
        processData: false,
        success: function (response, status, xhr) {
          if (xhr.status === 201 && response && response.success) {
            currentForm.find('.spinner').hide();
            currentForm.find('.cinode-success-msg').show(300);
            setTimeout(function () {
              currentForm.find('.cinode-success-msg').fadeOut('fast');
            }, 5000);
            // reset() keeps the values of checkboxes and selects, so the form can be sent again.
            currentForm.find('form')[0].reset();
            currentForm.find('.file-name').text('');
            resetCaptcha();
          } else {
            showError();
          }
        },
        // A 400 names the custom fields Cinode would refuse, so mark them.
        error: function (xhr) {
          var fields = xhr && xhr.responseJSON && xhr.responseJSON.fields;
          if (fields && typeof fields === 'object') {
            currentForm.find('.cinode-custom-field').each(function () {
              var reason = fields[$(this).attr('data-field-name')];
              var wrap = $(this).closest('.cinode-custom-field-wrap');
              if (reason === 'missing') {
                wrap.find('.cinode-custom-field-required').show();
              } else if (reason === 'invalid') {
                wrap.find('.cinode-custom-field-invalid').show();
              }
            });
          }
          showError();
        },
      });
    }
  });

});
