jQuery(document).ready(function ($) {
    const $container = $('#chatrix-chat-container');
    const $btn = $('#chatrix-floating-btn');
    const $window = $('#chatrix-chat-window');
    
    // Screens
    const $screenHome = $('#chatrix-screen-home');
    const $screenForm = $('#chatrix-screen-form');
    const $screenChat = $('#chatrix-screen-chat');

    // UI Elements
    const $messages = $('#chatrix-messages');
    const $chatContent = $('#chatrix-chat-content');
    const $input = $('#chatrix-input');
    const $sendBtn = $('#chatrix-send');
    const $micBtn = $('#chatrix-mic-btn');
    const $fileBtn = $('#chatrix-file-upload');
    const $backBtns = $('.chatrix-back-btn');
    const $recentChatCard = $('#chatrix-btn-recent-chat');
    
    let mediaRecorder;
    let audioChunks = [];
    let isRecording = false;

    function generateUUID() {
        if (typeof crypto !== 'undefined' && crypto.randomUUID) {
            return crypto.randomUUID();
        }
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
            var r = Math.random() * 16 | 0, v = c == 'x' ? r : (r & 0x3 | 0x8);
            return v.toString(16);
        });
    }

    let sessionId = localStorage.getItem('chatrix_session_id') || generateUUID();
    localStorage.setItem('chatrix_session_id', sessionId);
    const notifySound = new Audio(chatrix_vars.audio_url);

    let userData = JSON.parse(localStorage.getItem('chatrix_user_data')) || null;
    let chatHistory = JSON.parse(localStorage.getItem('chatrix_chat_history')) || [];
    let lastMsgId = localStorage.getItem('chatrix_last_msg_id') || 0;
    const chatrixNonce = (typeof chatrix_vars !== 'undefined' && chatrix_vars.nonce) ? chatrix_vars.nonce : '';

    // View Manager
    function updateHomeCards() {
        if (chatHistory.length > 0) {
            $('#chatrix-btn-new-chat').hide();
            $('#chatrix-btn-recent-chat').show();

            const lastMsg = chatHistory[chatHistory.length - 1];
            const timeStr = lastMsg && lastMsg.time ? new Date(lastMsg.time).toLocaleTimeString([], {hour: '2-digit', minute:'2-digit', hour12: true}) : 'Click to resume chat';
            $('#chatrix-btn-recent-chat .chatrix-recent-time').text(timeStr);
        } else {
            $('#chatrix-btn-new-chat').show();
            $('#chatrix-btn-recent-chat').hide();
        }
    }

    function switchScreen(screenId) {
        $('.chatrix-screen').addClass('hidden').removeClass('active');
        $(screenId).removeClass('hidden').addClass('active');
    }

    function syncHistoryFromServer() {
        if (!userData || !sessionId) return;
        $.ajax({
            url: chatrix_vars.rest_url + 'fetch-messages',
            method: 'POST',
            headers: { 'X-WP-Nonce': chatrixNonce },
            data: JSON.stringify({ sessionId: sessionId, last_id: 0 }),
            contentType: 'application/json',
            success: function (res) {
                if (res.success && res.messages) {
                    let maxId = 0;
                    const serverMessages = res.messages.map(msg => {
                        maxId = Math.max(maxId, msg.id);
                        return { text: msg.message_text, type: msg.message_type, time: msg.created_at };
                    });

                    // Preserve local-only items like the Info Card and combine with server messages
                    const infoCards = chatHistory.filter(m => m.isInfoCard);
                    
                    // Rebuild history: Info Card first, then server messages
                    chatHistory = [...infoCards, ...serverMessages];
                    
                    lastMsgId = maxId;
                    localStorage.setItem('chatrix_chat_history', JSON.stringify(chatHistory));
                    localStorage.setItem('chatrix_last_msg_id', lastMsgId);
                    
                    if (!$screenChat.hasClass('hidden')) {
                        renderHistory();
                    }
                    updateHomeCards();
                }
            }
        });
    }

    // Init card visibility on load
    updateHomeCards();
    if (userData) syncHistoryFromServer();

    // Toggle Chat Window
    $btn.on('click', () => {
        if ($window.hasClass('hidden')) {
            $window.removeClass('hidden');
            $('#chatrix-chat-icon').hide();
            $('#chatrix-close-icon').show();
            switchScreen('#chatrix-screen-home');
            syncHistoryFromServer(); // Sync whenever the window is opened
        } else {
            $window.addClass('hidden');
            $('#chatrix-chat-icon').show();
            $('#chatrix-close-icon').hide();
        }
    });

    $backBtns.on('click', function() {
        switchScreen('#chatrix-screen-home');
    });

    // Handle Auth States
    if (chatrix_vars.is_logged_in && (!userData || !userData.name)) {
        userData = { 
            name: chatrix_vars.user_name || 'Logged-In User', 
            phone: chatrix_vars.user_phone || '',
            avatar: chatrix_vars.user_avatar || ''
        };
        localStorage.setItem('chatrix_user_data', JSON.stringify(userData));
        syncHistoryFromServer();
    }

    $('#chatrix-btn-new-chat').on('click', function() {
        if (userData) {
            switchScreen('#chatrix-screen-chat');
            if (chatHistory.length === 0) {
                addMessage(`Welcome ${userData.name}! How can we help you today?`, 'bot', true);
            }
            syncHistoryFromServer();
            renderHistory();
        } else {
            switchScreen('#chatrix-screen-form');
        }
    });

    $('#chatrix-btn-recent-chat').on('click', function() {
        switchScreen('#chatrix-screen-chat');
        syncHistoryFromServer();
        renderHistory();
    });

    $('#chatrix-start-chat').on('click', function () {
        const name = $('#chatrix-user-name').val().trim();
        const phone = $('#chatrix-user-phone').val().trim();

        if (name && phone) {
            userData = { name, phone };
            localStorage.setItem('chatrix_user_data', JSON.stringify(userData));
            switchScreen('#chatrix-screen-chat');
            if (chatHistory.length === 0) {
                const infoCardHtml = `
                    <div class="chatrix-info-card">
                        <span class="chatrix-info-badge">Information</span>
                        <div class="chatrix-info-body">
                            <div class="chatrix-info-label">Full Name</div>
                            <div class="chatrix-info-value">${name}</div>
                            <div class="chatrix-info-label">Phone Number</div>
                            <div class="chatrix-info-value">${phone}</div>
                        </div>
                    </div>
                `;
                chatHistory.push({ text: infoCardHtml, type: 'user', time: new Date().toISOString(), isInfoCard: true });
                localStorage.setItem('chatrix_chat_history', JSON.stringify(chatHistory));
                $chatContent.append(infoCardHtml);
                addMessage(`Welcome ${name}! How can we help you today?`, 'bot');
            }
            renderHistory();
        } else {
            alert('Please enter your name and phone number.');
        }
    });

    // Formatting Messages
    function formatMessageText(text) {
        if (text.match(/\.(jpeg|jpg|gif|png)$/i)) {
            return `<img src="${text}" alt="attachment" />`;
        }
        if (text.match(/\.(m4a|mp3|wav|webm|ogg)$/i) || text.startsWith('blob:')) {
            return `<audio controls src="${text}"></audio>`;
        }
        return text;
    }

    function buildMessageDOM(text, type, timeStr) {
        const displayHtml = formatMessageText(text);
        const timeDisplay = timeStr ? `<div style="font-size:10px; color:#999; margin-${type==='user'?'left':'right'}:auto; margin-bottom:2px;">${timeStr}</div>` : '';
        const statusDisplay = type === 'user' ? `<div style="font-size:10px; color:#999; text-align:right; margin-top:2px;">Sent <span style="color:var(--chatrix-primary)">✓</span></div>` : '';
        
        return `
            <div style="display:flex; flex-direction:column; max-width:85%; align-self:${type==='user'?'flex-end':'flex-start'}">
                ${timeDisplay}
                <div class="chatrix-message chatrix-${type}">${displayHtml}</div>
                ${statusDisplay}
            </div>
        `;
    }

    function addMessage(text, type, skipSave = false, existingTime = null) {
        const timestamp = existingTime || new Date().toISOString();
        const timeStr = new Date(timestamp).toLocaleTimeString([], {hour: '2-digit', minute:'2-digit', hour12: true});
        
        const dom = buildMessageDOM(text, type, timeStr);
        $chatContent.append(dom);
        $messages.scrollTop($messages[0].scrollHeight);

        if (!existingTime) {
            chatHistory.push({ text, type, time: timestamp });
            localStorage.setItem('chatrix_chat_history', JSON.stringify(chatHistory));
        }

        if (type === 'bot' && skipSave) {
            if ($window.hasClass('hidden')) $window.removeClass('hidden');
            notifySound.play().catch(() => {});
        }

        if (type === 'user' && !skipSave) {
            $.ajax({
                url: chatrix_vars.rest_url + 'save-message',
                method: 'POST',
                headers: { 'X-WP-Nonce': chatrixNonce },
                data: JSON.stringify({
                    sessionId: sessionId,
                    userName: userData.name,
                    userPhone: userData.phone,
                    userAvatar: userData.avatar || '',
                    text: text,
                    type: 'user'
                }),
                contentType: 'application/json',
                success: function (res) {
                    if (res.success && res.message_id) {
                        lastMsgId = Math.max(lastMsgId, res.message_id);
                        localStorage.setItem('chatrix_last_msg_id', lastMsgId);
                    }
                },
                error: function (xhr, status, error) {
                    console.error("Save Message Failed. Status: " + status, xhr.responseText);
                    alert("Message send failed. Please refresh the page. Network error.");
                }
            });
        }
    }

    function renderHistory() {
        $chatContent.empty();
        chatHistory.forEach(msg => {
            if (msg.isInfoCard) {
                $chatContent.append(msg.text);
                return;
            }
            const timeStr = msg.time ? new Date(msg.time).toLocaleTimeString([], {hour: '2-digit', minute:'2-digit', hour12: true}) : '';
            const dom = buildMessageDOM(msg.text, msg.type, timeStr);
            $chatContent.append(dom);
        });
        setTimeout(() => {
            if ($messages.length) $messages.scrollTop($messages[0].scrollHeight);
        }, 50);
    }

    $input.on('input', function() {
        if ($(this).val().trim() !== '') {
            $sendBtn.removeClass('hidden');
            $micBtn.addClass('hidden');
        } else {
            $sendBtn.addClass('hidden');
            $micBtn.removeClass('hidden');
        }
    });

    function sendTextMessage() {
        const text = $input.val().trim();
        if (text && userData) {
            addMessage(text, 'user');
            $input.val('');
            $input.trigger('input');
        }
    }

    $sendBtn.on('click', sendTextMessage);
    $input.on('keypress', (e) => { if (e.which === 13) sendTextMessage(); });

    // File Upload Handler
    $fileBtn.on('change', function(e) {
        const file = e.target.files[0];
        if (!file) return;

        const formData = new FormData();
        formData.append('file', file);
        formData.append('sessionId', sessionId);
        
        // Add a temporary loading message
        const loadHtml = `<div class="chatrix-message chatrix-user" id="chatrix-upload-temp"><em>Uploading...</em></div>`;
        $chatContent.append(loadHtml);
        $messages.scrollTop($messages[0].scrollHeight);

        $.ajax({
            url: chatrix_vars.rest_url + 'upload-media',
            method: 'POST',
            headers: { 'X-WP-Nonce': chatrixNonce },
            data: formData,
            processData: false,
            contentType: false,
            success: function(res) {
                $('#chatrix-upload-temp').remove();
                if (res.success && res.url) {
                    addMessage(res.url, 'user');
                } else {
                    alert("Upload failed.");
                }
            },
            error: function() {
                $('#chatrix-upload-temp').remove();
                alert("Upload failed.");
            }
        });
    });

    // Voice Recording Handler
    $micBtn.on('click', async function() {
        if (!isRecording) {
            try {
                const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
                mediaRecorder = new MediaRecorder(stream);
                audioChunks = [];

                mediaRecorder.ondataavailable = e => {
                    if (e.data.size > 0) audioChunks.push(e.data);
                };

                mediaRecorder.onstop = () => {
                    const audioBlob = new Blob(audioChunks, { type: 'audio/webm' });
                    const audioFile = new File([audioBlob], "voice_memo.webm", { type: "audio/webm" });

                    const formData = new FormData();
                    formData.append('file', audioFile);

                    const loadHtml = `<div class="chatrix-message chatrix-user" id="chatrix-upload-temp"><em>Uploading Voice Note...</em></div>`;
                    $chatContent.append(loadHtml);
                    $messages.scrollTop($messages[0].scrollHeight);

                    $.ajax({
                        url: chatrix_vars.rest_url + 'upload-media',
                        method: 'POST',
                        headers: { 'X-WP-Nonce': chatrixNonce },
                        data: formData,
                        processData: false,
                        contentType: false,
                        success: function(res) {
                            $('#chatrix-upload-temp').remove();
                            if (res.success && res.url) {
                                addMessage(res.url, 'user');
                            }
                        }
                    });
                };

                mediaRecorder.start();
                isRecording = true;
                $micBtn.addClass('recording');
                $input.attr('placeholder', 'Recording audio...');
                $input.prop('disabled', true);
            } catch (err) {
                alert("Microphone permission denied.");
            }
        } else {
            mediaRecorder.stop();
            isRecording = false;
            $micBtn.removeClass('recording');
            $input.attr('placeholder', 'Write your message...');
            $input.prop('disabled', false);
        }
    });

    // Polling Messages
    setInterval(() => {
        if (!userData || $screenChat.hasClass('hidden')) return;
        $.ajax({
            url: chatrix_vars.rest_url + 'fetch-messages',
            method: 'POST',
            headers: { 'X-WP-Nonce': chatrixNonce },
            data: JSON.stringify({ sessionId: sessionId, last_id: lastMsgId }),
            contentType: 'application/json',
            success: function (res) {
                if (res.success && res.messages && res.messages.length > 0) {
                    res.messages.forEach(msg => {
                        if (msg.message_type === 'bot') {
                            addMessage(msg.message_text, 'bot', true, msg.created_at);
                        }
                        lastMsgId = Math.max(lastMsgId, msg.id);
                    });
                    localStorage.setItem('chatrix_last_msg_id', lastMsgId);
                }
            }
        });
    }, 3000);

    // Image Lightbox
    $('body').on('click', '#chatrix-chat-content img', function(e) {
        const src = $(this).attr('src');
        const $overlay = $('#chatrix-image-overlay');
        $overlay.find('img').attr('src', src);
        $overlay.addClass('active');
    });

    $('body').on('click', '#chatrix-image-overlay', function() {
        $(this).removeClass('active');
    });
});
