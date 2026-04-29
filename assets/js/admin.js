jQuery(document).ready(function ($) {
    // Media Uploader for Logo
    $(document).on('click', '.chatrix-upload-button-premium', function (e) {
        e.preventDefault();
        var custom_uploader = wp.media({
            title: 'Select Chat Logo',
            button: { text: 'Use this logo' },
            multiple: false
        }).on('select', function () {
            var attachment = custom_uploader.state().get('selection').first().toJSON();
            $('#chatrix_custom_logo').val(attachment.url);
            $('#chatrix-preview-logo').attr('src', attachment.url);
        }).open();
    });

    // Color Picker with Live Preview
    if ($('.chatrix-color-picker').length) {
        $('.chatrix-color-picker').wpColorPicker({
            change: function (event, ui) {
                const color = ui.color.toString();
                $('#chatrix-preview-bubble').css('background', color);
                $('#chatrix-preview-bubble').css('box-shadow', `0 6px 20px ${color}44`);
            }
        });
    }

    // Initial color for preview
    const initialColor = $('#chatrix_primary_color').val();
    if (initialColor) {
        $('#chatrix-preview-bubble').css('background', initialColor);
        $('#chatrix-preview-bubble').css('box-shadow', `0 6px 20px ${initialColor}44`);
    }

    // Inbox Search
    $('#chatrix-inbox-search').on('input', function () {
        const val = $(this).val().toLowerCase();
        $('.chatrix-session-card').each(function () {
            const name = $(this).find('.chatrix-display-name').text().toLowerCase();
            const sid = $(this).data('sid').toString().toLowerCase();
            if (name.includes(val) || sid.includes(val)) {
                $(this).show();
            } else {
                $(this).hide();
            }
        });
    });

    // Dashboard Inbox Logic - Use delegation for dynamic items
    $(document).on('click', '.chatrix-session-card', function () {
        const sid = $(this).data('sid');
        const $this = $(this);
        $('.chatrix-session-card').removeClass('active');
        $this.addClass('active');

        // Mark as read via AJAX
        if ($this.hasClass('chatrix-unread')) {
            $.ajax({
                url: chatrixAdminVars.rest_url.replace('dashboard-reply', 'mark-read'),
                method: 'POST',
                headers: { 'X-WP-Nonce': chatrixAdminVars.nonce },
                data: JSON.stringify({ sessionId: sid }),
                contentType: 'application/json',
                success: function () {
                    $this.removeClass('chatrix-unread');
                    $this.find('.chatrix-unread-indicator').remove();
                }
            });
        }

        const messages = window.chatrixData[sid] || [];

        let vName = 'Guest';
        let vPhone = '';
        let vAvatar = '';
        for (let m of messages) {
            if (m.user_name && m.user_name !== 'Admin') {
                vName = m.user_name;
            }
            if (m.userPhone || m.user_phone) {
                vPhone = m.userPhone || m.user_phone;
            }
            if (m.userAvatar || m.user_avatar) {
                vAvatar = m.userAvatar || m.user_avatar;
            }
        }
        const initial = vName.charAt(0).toUpperCase();
        const avatarHtml = vAvatar ? `<img src="${vAvatar}" style="width:100%; height:100%; border-radius:50%; object-fit:cover;">` : `<span>${initial}</span>`;

        let phoneHtml = vPhone ? `<small style="display:block; font-size:11px; color:#aaa; margin-top:2px;">Phone: ${vPhone}</small>` : '';

        let html = `
            <div class="chatrix-chat-history-header" style="position: sticky; top: 0; z-index: 30; background: #fff; border-bottom: 1px solid #f0f0f1;">
                <div class="chatrix-header-avatar">${avatarHtml}</div>
                <div class="chatrix-header-info">
                    <strong>${vName}</strong>
                    <small style="display:block; font-size:11px; color:#aaa;">ID: ${sid}</small>
                    ${phoneHtml}
                </div>
            </div>
            <div id="chatrix-real-chat-content" style="display:flex; flex-direction:column; gap:12px; padding: 20px;">
        `;

        // Ensure we sort messages by ID or timestamp before rendering to avoid mixed order
        const sortedMessages = [...messages].sort((a, b) => {
            return new Date(a.created_at) - new Date(b.created_at);
        });

        function formatMessageText(text) {
            if (text.match(/\.(jpeg|jpg|gif|png)$/i)) {
                return `<img src="${text}" alt="attachment" style="max-width:200px; border-radius:8px;">`;
            }
            if (text.match(/\.(m4a|mp3|wav|webm|ogg)$/i) || text.startsWith('blob:')) {
                return `<audio controls src="${text}" style="max-width:200px; height:30px;"></audio>`;
            }
            return text;
        }

        sortedMessages.forEach(msg => {
            const cls = msg.message_type === 'user' ? 'chatrix-visitor-msg' : 'chatrix-admin-msg';
            const displayHtml = formatMessageText(msg.message_text);
            html += `<div class="${cls}">${displayHtml}</div>`;
        });

        html += `</div>`;

        $('#chatrix-chat-history-content').html(html);
        $('.chatrix-dashboard-reply-area-premium').show();

        const $container = $('#chatrix-chat-history-container');
        $container.scrollTop($container[0].scrollHeight);
    });

    const notifySound = new Audio(chatrixAdminVars.audio_url);
    let adminLastMsgId = 0;

    if (window.chatrixData) {
        Object.values(window.chatrixData).forEach(msgs => {
            msgs.forEach(m => {
                adminLastMsgId = Math.max(adminLastMsgId, parseInt(m.id || 0));
            });
        });
    }

    function handleIncomingMessage(data, sid, msgId) {
        let msgIdInt = parseInt(msgId) || 0;
        if (msgIdInt > 0 && msgIdInt <= adminLastMsgId) return;
        if (msgIdInt > 0) adminLastMsgId = msgIdInt;

        if (!window.chatrixData[sid]) {
            window.chatrixData[sid] = [];
        }

        // Prevent duplicate insertions
        const exists = window.chatrixData[sid].some(m => parseInt(m.id || 0) === msgIdInt && msgIdInt !== 0);
        if (exists) return;

        window.chatrixData[sid].push({
            id: msgIdInt,
            message_text: data.message_text,
            message_type: data.message_type,
            user_name: data.userName || data.user_name || 'Guest',
            created_at: data.created_at || new Date().toISOString()
        });

        notifySound.play().catch(e => console.log("Audio play blocked: ", e));

        let $sessionCard = $(`.chatrix-session-card[data-sid="${sid}"]`);
        if ($sessionCard.length === 0) {
            const initial = (data.userName || 'G').charAt(0).toUpperCase();
            const newCard = `
                <div class="chatrix-session-card chatrix-unread" data-sid="${sid}">
                    <div class="chatrix-session-avatar"><span>${initial}</span></div>
                    <div class="chatrix-session-info">
                        <div class="chatrix-session-top">
                            <span class="chatrix-display-name">${data.userName || 'Guest'}</span>
                            <span class="chatrix-msg-time">Now</span>
                        </div>
                        <div class="chatrix-session-bottom">
                            <span class="chatrix-last-msg-text">${data.message_text.substring(0, 45)}...</span>
                            <div class="chatrix-unread-indicator"></div>
                        </div>
                    </div>
                </div>
            `;
            $('.chatrix-sessions-list-premium').prepend(newCard);
        } else {
            $sessionCard.find('.chatrix-last-msg-text').text(data.message_text.substring(0, 45) + '...');
            $sessionCard.find('.chatrix-msg-time').text('Now');
            if (!$sessionCard.hasClass('active')) {
                $sessionCard.addClass('chatrix-unread');
                if ($sessionCard.find('.chatrix-unread-indicator').length === 0) {
                    $sessionCard.find('.chatrix-session-bottom').append('<div class="chatrix-unread-indicator"></div>');
                }
            }
            $('.chatrix-sessions-list-premium').prepend($sessionCard);
        }

        if ($(`.chatrix-session-card[data-sid="${sid}"]`).hasClass('active')) {
            const cls = data.message_type === 'user' ? 'chatrix-visitor-msg' : 'chatrix-admin-msg';
            const msgHtml = `<div class="${cls}">${data.message_text}</div>`;
            $('#chatrix-real-chat-content').append(msgHtml);
            const $container = $('#chatrix-chat-history-container');
            $container.scrollTop($container[0].scrollHeight);

            // Mark read
            if (data.message_type === 'user') {
                $.ajax({
                    url: chatrixAdminVars.rest_url.replace('dashboard-reply', 'mark-read'),
                    method: 'POST',
                    headers: { 'X-WP-Nonce': chatrixAdminVars.nonce },
                    data: JSON.stringify({ sessionId: sid }),
                    contentType: 'application/json',
                    success: function () {
                        let $card = $(`.chatrix-session-card[data-sid="${sid}"]`);
                        $card.removeClass('chatrix-unread');
                        $card.find('.chatrix-unread-indicator').remove();
                    }
                });
            }
        }
    }

    // Polling updates for Website mode
    setInterval(() => {
            $.ajax({
                url: chatrixAdminVars.fetch_url,
                method: 'POST',
                headers: { 'X-WP-Nonce': chatrixAdminVars.nonce },
                data: JSON.stringify({ sessionId: 'all', last_id: adminLastMsgId }),
                contentType: 'application/json',
                success: function (res) {
                    if (res.success && res.messages && res.messages.length > 0) {
                        res.messages.forEach(msg => {
                            if (msg.message_type === 'user') {
                                handleIncomingMessage({
                                    message_text: msg.message_text,
                                    message_type: msg.message_type,
                                    userName: msg.user_name,
                                    created_at: msg.created_at
                                }, msg.session_id, parseInt(msg.id));
                            } else {
                                adminLastMsgId = Math.max(adminLastMsgId, parseInt(msg.id));
                            }
                        });
                    }
                }
            });
        }, 3000);

    // Image Lightbox for Admin
    $(document).on('click', '#chatrix-real-chat-content img', function() {
        const src = $(this).attr('src');
        let $overlay = $('#chatrix-image-overlay');
        if ($overlay.length === 0) {
            $overlay = $('<div id="chatrix-image-overlay" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.9);z-index:999999;cursor:pointer;align-items:center;justify-content:center;"><img src="" style="max-width:90%;max-height:90%;object-fit:contain;border-radius:4px;" alt="Preview"></div>');
            $('body').append($overlay);
            $overlay.on('click', function() { $(this).removeClass('active').hide(); });
        }
        $overlay.find('img').attr('src', src);
        $overlay.css('display', 'flex').addClass('active');
    });

    $(document).on('click', '#chatrix-dashboard-send', function () {
        const sid = $('.chatrix-session-card.active').data('sid');
        const text = $('#chatrix-dashboard-reply-input').val().trim();

        if (text && sid) {
            $(this).prop('disabled', true);
            $.ajax({
                url: chatrixAdminVars.rest_url,
                method: 'POST',
                headers: { 'X-WP-Nonce': chatrixAdminVars.nonce },
                data: JSON.stringify({ sessionId: sid, text: text }),
                contentType: 'application/json',
                success: function () {
                    $('#chatrix-dashboard-reply-input').val('');

                    // Add it to the local Data array so it persists if they click off and back
                    if (!window.chatrixData[sid]) window.chatrixData[sid] = [];
                    window.chatrixData[sid].push({
                        id: 0, // Mock ID since we don't have the exact DB insert ID here, fetch polling will grab real ones eventually
                        message_text: text,
                        message_type: 'bot',
                        user_name: 'Admin',
                        created_at: new Date().toISOString()
                    });

                    $('#chatrix-real-chat-content').append(`<div class="chatrix-admin-msg">${text}</div>`);
                    const $container = $('#chatrix-chat-history-container');
                    $container.scrollTop($container[0].scrollHeight);
                },
                error: function (xhr, status, error) {
                    console.error('Send Message Failed:', xhr.responseText);
                    alert("Sending failed. HTTP " + xhr.status + ": " + (xhr.responseJSON?.message || error));
                },
                complete: function () {
                    $('#chatrix-dashboard-send').prop('disabled', false);
                }
            });
        }
    });

    // Auto-expand textarea
    $(document).on('input', '#chatrix-dashboard-reply-input', function () {
        this.style.height = 'auto';
        this.style.height = (this.scrollHeight) + 'px';
    });
});
