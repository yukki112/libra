<?php
// Send Message to Admin page.  Provides a simple chat interface for
// students and non‑staff to communicate with the system administrator.
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/config.php';
require_login();
$u = current_user();
// Only students and non‑staff should access this page.  Staff and
// administrators may access future admin‑facing messaging modules.
if (!in_array($u['role'], ['student','non_staff'], true)) {
    header('Location: dashboard.php');
    exit;
}
include __DIR__ . '/_header.php';
?>

<!-- Modern Chatbot CSS -->
<style>
.chatbot-container {
    max-width: 800px;
    margin: 0 auto;
    background: #ffffff;
    border-radius: 20px;
    box-shadow: 0 10px 40px rgba(0, 0, 0, 0.08);
    overflow: hidden;
    height: 80vh;
    display: flex;
    flex-direction: column;
    font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
}

.chatbot-header {
    background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    color: white;
    padding: 20px 24px;
    display: flex;
    align-items: center;
    gap: 12px;
}

.chatbot-avatar {
    width: 40px;
    height: 40px;
    background: white;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #667eea;
    font-weight: bold;
    font-size: 18px;
}

.chatbot-info h3 {
    margin: 0;
    font-size: 18px;
    font-weight: 600;
}

.chatbot-info p {
    margin: 4px 0 0;
    font-size: 13px;
    opacity: 0.9;
}

.chatbot-status {
    width: 8px;
    height: 8px;
    background: #4ade80;
    border-radius: 50%;
    margin-left: auto;
}

.chatbot-messages {
    flex: 1;
    padding: 20px;
    overflow-y: auto;
    background: #f8fafc;
    display: flex;
    flex-direction: column;
    gap: 16px;
}

.message {
    max-width: 70%;
    padding: 12px 16px;
    border-radius: 18px;
    line-height: 1.4;
    word-wrap: break-word;
    animation: fadeIn 0.3s ease;
}

.message-user {
    background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    color: white;
    margin-left: auto;
    border-bottom-right-radius: 4px;
    box-shadow: 0 2px 8px rgba(102, 126, 234, 0.2);
}

.message-bot {
    background: white;
    color: #374151;
    margin-right: auto;
    border-bottom-left-radius: 4px;
    box-shadow: 0 2px 8px rgba(0, 0, 0, 0.06);
    border: 1px solid #e5e7eb;
}

.message-time {
    font-size: 11px;
    opacity: 0.7;
    margin-top: 4px;
    text-align: right;
}

.message-bot .message-time {
    text-align: left;
}

.quick-chats-container {
    padding: 16px 20px;
    background: white;
    border-top: 1px solid #e5e7eb;
}

.quick-chats-title {
    font-size: 13px;
    color: #6b7280;
    margin-bottom: 12px;
    font-weight: 500;
    text-transform: uppercase;
    letter-spacing: 0.5px;
}

.quick-chats-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 10px;
}

.quick-chat-option {
    background: #f8fafc;
    border: 1px solid #e5e7eb;
    border-radius: 12px;
    padding: 12px 16px;
    cursor: pointer;
    transition: all 0.2s ease;
    font-size: 14px;
    color: #374151;
    text-align: left;
}

.quick-chat-option:hover {
    background: #f1f5f9;
    transform: translateY(-1px);
    box-shadow: 0 4px 12px rgba(0, 0, 0, 0.05);
}

.quick-chat-option:active {
    transform: translateY(0);
}

.chat-input-container {
    padding: 20px;
    background: white;
    border-top: 1px solid #e5e7eb;
    display: flex;
    gap: 12px;
    align-items: flex-end;
}

.chat-input-wrapper {
    flex: 1;
    display: flex;
    align-items: center;
    background: #f8fafc;
    border-radius: 24px;
    padding: 8px 16px;
    border: 1px solid #e5e7eb;
    transition: border-color 0.2s;
}

.chat-input-wrapper:focus-within {
    border-color: #667eea;
    box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.1);
}

.chat-input {
    flex: 1;
    border: none;
    background: transparent;
    padding: 8px 0;
    font-size: 15px;
    color: #374151;
    outline: none;
    resize: none;
    max-height: 120px;
    min-height: 24px;
}

.chat-input::placeholder {
    color: #9ca3af;
}

.chat-action-btn {
    background: none;
    border: none;
    padding: 8px;
    cursor: pointer;
    color: #6b7280;
    border-radius: 50%;
    transition: all 0.2s;
    display: flex;
    align-items: center;
    justify-content: center;
}

.chat-action-btn:hover {
    background: #f3f4f6;
    color: #374151;
}

.send-btn {
    background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    color: white;
    width: 44px;
    height: 44px;
    border-radius: 50%;
    border: none;
    cursor: pointer;
    transition: all 0.2s;
    display: flex;
    align-items: center;
    justify-content: center;
    box-shadow: 0 4px 12px rgba(102, 126, 234, 0.3);
}

.send-btn:hover {
    transform: translateY(-2px);
    box-shadow: 0 6px 16px rgba(102, 126, 234, 0.4);
}

.send-btn:active {
    transform: translateY(0);
}

.file-attachment {
    background: white;
    border: 1px solid #e5e7eb;
    border-radius: 12px;
    padding: 12px;
    margin-top: 8px;
    display: flex;
    align-items: center;
    gap: 12px;
    animation: slideIn 0.3s ease;
}

.file-icon {
    color: #667eea;
}

.file-info {
    flex: 1;
}

.file-name {
    font-size: 14px;
    color: #374151;
    margin-bottom: 2px;
}

.file-size {
    font-size: 12px;
    color: #6b7280;
}

.remove-file {
    background: none;
    border: none;
    color: #ef4444;
    cursor: pointer;
    padding: 4px;
    border-radius: 4px;
}

.remove-file:hover {
    background: #fee2e2;
}

@keyframes fadeIn {
    from {
        opacity: 0;
        transform: translateY(10px);
    }
    to {
        opacity: 1;
        transform: translateY(0);
    }
}

@keyframes slideIn {
    from {
        opacity: 0;
        transform: translateX(-20px);
    }
    to {
        opacity: 1;
        transform: translateX(0);
    }
}

.typing-indicator {
    display: flex;
    align-items: center;
    gap: 4px;
    padding: 12px 16px;
    background: white;
    border-radius: 18px;
    width: fit-content;
    box-shadow: 0 2px 8px rgba(0, 0, 0, 0.06);
    border: 1px solid #e5e7eb;
}

.typing-dot {
    width: 8px;
    height: 8px;
    background: #6b7280;
    border-radius: 50%;
    animation: typing 1.4s infinite;
}

.typing-dot:nth-child(2) {
    animation-delay: 0.2s;
}

.typing-dot:nth-child(3) {
    animation-delay: 0.4s;
}

@keyframes typing {
    0%, 60%, 100% {
        transform: translateY(0);
        opacity: 0.4;
    }
    30% {
        transform: translateY(-6px);
        opacity: 1;
    }
}

.empty-state {
    text-align: center;
    padding: 40px 20px;
    color: #6b7280;
}

.empty-state-icon {
    font-size: 48px;
    margin-bottom: 16px;
    opacity: 0.5;
}

.empty-state-text {
    font-size: 15px;
}

/* Responsive adjustments */
@media (max-width: 640px) {
    .chatbot-container {
        height: 90vh;
        border-radius: 0;
    }
    
    .quick-chats-grid {
        grid-template-columns: 1fr;
    }
}
</style>

<!-- Chatbot Container -->
<div class="chatbot-container">
    <!-- Chat Header -->
    <div class="chatbot-header">
        <div class="chatbot-avatar">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor">
                <path d="M20 2H4c-1.1 0-1.99.9-1.99 2L2 22l4-4h14c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm-7 12h-2v-2h2v2zm0-4h-2V6h2v4z"/>
            </svg>
        </div>
        <div class="chatbot-info">
            <h3>Library Support</h3>
            <p>Get help with library services</p>
        </div>
        <div class="chatbot-status" title="Online"></div>
    </div>

    <!-- Messages Area -->
    <div class="chatbot-messages" id="messages">
        <!-- Initial bot message -->
        <div class="message message-bot">
            <div>Hello! I'm here to help you with library services. You can ask me about:</div>
            <div class="message-time">Just now</div>
        </div>
    </div>

    <!-- Quick Chat Options -->
    <div class="quick-chats-container">
        <div class="quick-chats-title">Quick Questions</div>
        <div class="quick-chats-grid" id="quickChats">
            <button class="quick-chat-option" data-message="How do I borrow a book?">
                📚 How to borrow books
            </button>
            <button class="quick-chat-option" data-message="What are the library hours?">
                ⏰ Library hours
            </button>
            <button class="quick-chat-option" data-message="How do I reserve a study room?">
                🏢 Study room reservation
            </button>
            <button class="quick-chat-option" data-message="Where can I find e-books?">
                📖 E-books access
            </button>
            <button class="quick-chat-option" data-message="What's my borrowing limit?">
                🔢 Borrowing limits
            </button>
            <button class="quick-chat-option" data-message="How do I renew a book?">
                🔄 Book renewal
            </button>
            <button class="quick-chat-option" data-message="Where are the computers located?">
                💻 Computer access
            </button>
            <button class="quick-chat-option" data-message="How do I report a lost book?">
                ⚠️ Report lost book
            </button>
        </div>
    </div>

    <!-- Input Area -->
    <div class="chat-input-container">
        <div class="chat-input-wrapper">
            <button class="chat-action-btn" id="attachBtn" title="Attach file">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"/>
                </svg>
            </button>
            <textarea 
                id="msgInput" 
                class="chat-input" 
                placeholder="Type your message here..."
                rows="1"
            ></textarea>
            <button class="chat-action-btn" id="voiceBtn" title="Voice message">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M12 1a3 3 0 0 0-3 3v8a3 3 0 0 0 6 0V4a3 3 0 0 0-3-3z"/>
                    <path d="M19 10v2a7 7 0 0 1-14 0v-2"/>
                    <line x1="12" y1="19" x2="12" y2="23"/>
                    <line x1="8" y1="23" x2="16" y2="23"/>
                </svg>
            </button>
        </div>
        <button class="send-btn" id="sendBtn" title="Send message">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <line x1="22" y1="2" x2="11" y2="13"/>
                <polygon points="22 2 15 22 11 13 2 9 22 2"/>
            </svg>
        </button>
    </div>
</div>

<!-- Hidden file input -->
<input type="file" id="fileInput" style="display:none;" />

<script>
// Utility functions
function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}

function formatTime(dateString) {
    const date = new Date(dateString);
    return date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
}

// Chat functionality
class LibraryChatbot {
    constructor() {
        this.messagesContainer = document.getElementById('messages');
        this.input = document.getElementById('msgInput');
        this.sendBtn = document.getElementById('sendBtn');
        this.attachBtn = document.getElementById('attachBtn');
        this.fileInput = document.getElementById('fileInput');
        this.voiceBtn = document.getElementById('voiceBtn');
        this.quickChats = document.querySelectorAll('.quick-chat-option');
        this.attachedFile = null;
        
        this.initialize();
    }

    initialize() {
        this.setupEventListeners();
        this.loadMessages();
        this.startPolling();
        this.adjustInputHeight();
    }

    setupEventListeners() {
        // Send message on button click
        this.sendBtn.addEventListener('click', () => this.sendMessage());
        
        // Send message on Enter (with Shift for new line)
        this.input.addEventListener('keypress', (e) => {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                this.sendMessage();
            }
        });
        
        // Auto-resize textarea
        this.input.addEventListener('input', () => this.adjustInputHeight());
        
        // Attach file
        this.attachBtn.addEventListener('click', () => this.fileInput.click());
        this.fileInput.addEventListener('change', (e) => this.handleFileSelect(e));
        
        // Quick chat options
        this.quickChats.forEach(option => {
            option.addEventListener('click', (e) => {
                const message = e.target.dataset.message;
                this.sendQuickChat(message);
            });
        });
        
        // Voice message placeholder
        this.voiceBtn.addEventListener('click', () => {
            this.showBotTyping();
            setTimeout(() => {
                this.addBotMessage("Voice messages will be available soon! For now, please type your message.");
            }, 1000);
        });
    }

    adjustInputHeight() {
        this.input.style.height = 'auto';
        this.input.style.height = Math.min(this.input.scrollHeight, 120) + 'px';
    }

    showBotTyping() {
        const typingIndicator = document.createElement('div');
        typingIndicator.className = 'typing-indicator';
        typingIndicator.innerHTML = `
            <div class="typing-dot"></div>
            <div class="typing-dot"></div>
            <div class="typing-dot"></div>
        `;
        this.messagesContainer.appendChild(typingIndicator);
        this.scrollToBottom();
        return typingIndicator;
    }

    removeTypingIndicator(indicator) {
        if (indicator && indicator.parentNode) {
            indicator.parentNode.removeChild(indicator);
        }
    }

    async sendMessage() {
        const text = this.input.value.trim();
        if (!text && !this.attachedFile) return;
        
        // Clear input
        this.input.value = '';
        this.adjustInputHeight();
        
        // Show user message
        this.addUserMessage(text, this.attachedFile);
        
        // Handle file attachment if present
        let content = text;
        if (this.attachedFile) {
            content = await this.uploadFile(this.attachedFile);
            this.attachedFile = null;
        }
        
        // Show bot typing indicator
        const typing = this.showBotTyping();
        
        try {
            // Send to server
            const response = await fetch('../api/messages.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ content: content })
            });
            
            if (!response.ok) throw new Error('Failed to send message');
            
            // Simulate bot response (in a real app, this would come from the server)
            setTimeout(() => {
                this.removeTypingIndicator(typing);
                this.generateBotResponse(text);
                this.loadMessages();
            }, 1500);
            
        } catch (error) {
            console.error('Error sending message:', error);
            this.removeTypingIndicator(typing);
            this.addBotMessage("Sorry, I couldn't send your message. Please try again.");
        }
    }

    sendQuickChat(message) {
        this.input.value = message;
        this.sendMessage();
    }

    async uploadFile(file) {
        // Simulate file upload
        return `[file]uploads/${file.name}|${file.name}`;
    }

    handleFileSelect(event) {
        const file = event.target.files[0];
        if (!file) return;
        
        this.attachedFile = file;
        this.showFileAttachment(file);
        this.fileInput.value = '';
    }

    showFileAttachment(file) {
        // Remove existing attachment if any
        const existing = document.querySelector('.file-attachment');
        if (existing) existing.remove();
        
        const fileSize = (file.size / 1024).toFixed(1) + ' KB';
        
        const attachment = document.createElement('div');
        attachment.className = 'file-attachment';
        attachment.innerHTML = `
            <div class="file-icon">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="currentColor">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                    <polyline points="14 2 14 8 20 8"/>
                    <line x1="16" y1="13" x2="8" y2="13"/>
                    <line x1="16" y1="17" x2="8" y2="17"/>
                    <polyline points="10 9 9 9 8 9"/>
                </svg>
            </div>
            <div class="file-info">
                <div class="file-name">${escapeHtml(file.name)}</div>
                <div class="file-size">${fileSize}</div>
            </div>
            <button class="remove-file" title="Remove file">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <line x1="18" y1="6" x2="6" y2="18"/>
                    <line x1="6" y1="6" x2="18" y2="18"/>
                </svg>
            </button>
        `;
        
        // Insert before input container
        const container = document.querySelector('.chat-input-container');
        container.parentNode.insertBefore(attachment, container);
        
        // Add remove functionality
        attachment.querySelector('.remove-file').addEventListener('click', () => {
            this.attachedFile = null;
            attachment.remove();
        });
    }

    addUserMessage(text, file = null) {
        const messageDiv = document.createElement('div');
        messageDiv.className = 'message message-user';
        
        let content = escapeHtml(text);
        if (file) {
            content += `<br><small>📎 ${escapeHtml(file.name)} attached</small>`;
        }
        
        messageDiv.innerHTML = `
            <div>${content}</div>
            <div class="message-time">${formatTime(new Date())}</div>
        `;
        
        this.messagesContainer.appendChild(messageDiv);
        this.scrollToBottom();
    }

    addBotMessage(text) {
        const messageDiv = document.createElement('div');
        messageDiv.className = 'message message-bot';
        
        messageDiv.innerHTML = `
            <div>${escapeHtml(text)}</div>
            <div class="message-time">${formatTime(new Date())}</div>
        `;
        
        this.messagesContainer.appendChild(messageDiv);
        this.scrollToBottom();
    }

    generateBotResponse(userMessage) {
        const responses = {
            'book': "You can borrow books by visiting the circulation desk with your student ID. The borrowing period is 14 days, with up to 2 extensions allowed.",
            'hours': "The library is open Monday to Friday from 8:00 AM to 8:00 PM, and Saturday from 9:00 AM to 5:00 PM.",
            'reserve': "Study rooms can be reserved through the library website or at the information desk. Maximum reservation is 2 hours per day.",
            'ebook': "E-books are available through our digital library portal. You can access them using your student credentials.",
            'limit': "Students can borrow up to 5 books at a time. Faculty can borrow up to 10 books.",
            'renew': "You can renew books through your online account, at the circulation desk, or by calling the library. Up to 2 renewals allowed.",
            'computer': "Computers are available on the 2nd floor. Printing and scanning services are also available.",
            'report': "To report a lost book, please visit the circulation desk or use the 'Lost/Damaged Report' form on our website."
        };
        
        const lowerMsg = userMessage.toLowerCase();
        let response = "Thank you for your message! A librarian will respond to you shortly.";
        
        if (lowerMsg.includes('borrow') || lowerMsg.includes('book')) {
            response = responses.book;
        } else if (lowerMsg.includes('hour') || lowerMsg.includes('open')) {
            response = responses.hours;
        } else if (lowerMsg.includes('study room') || lowerMsg.includes('reserve')) {
            response = responses.reserve;
        } else if (lowerMsg.includes('ebook') || lowerMsg.includes('digital')) {
            response = responses.ebook;
        } else if (lowerMsg.includes('limit') || lowerMsg.includes('how many')) {
            response = responses.limit;
        } else if (lowerMsg.includes('renew') || lowerMsg.includes('extend')) {
            response = responses.renew;
        } else if (lowerMsg.includes('computer') || lowerMsg.includes('print')) {
            response = responses.computer;
        } else if (lowerMsg.includes('lost') || lowerMsg.includes('damage')) {
            response = responses.report;
        }
        
        this.addBotMessage(response);
    }

    async loadMessages() {
        try {
            const response = await fetch('../api/messages.php');
            const messages = await response.json();
            
            if (!Array.isArray(messages)) return;
            
            // Filter messages for this chat (in real app, filter by receiver_id)
            const chatMessages = messages.filter(msg => 
                msg.sender_id == <?= (int)$u['id'] ?> || msg.receiver_id == <?= (int)$u['id'] ?>
            );
            
            this.displayMessages(chatMessages);
            
        } catch (error) {
            console.error('Error loading messages:', error);
        }
    }

    displayMessages(messages) {
        this.messagesContainer.innerHTML = '';
        
        if (messages.length === 0) {
            this.showEmptyState();
            return;
        }
        
        messages.forEach(msg => {
            const isUser = msg.sender_id == <?= (int)$u['id'] ?>;
            const messageDiv = document.createElement('div');
            messageDiv.className = `message ${isUser ? 'message-user' : 'message-bot'}`;
            
            let content = escapeHtml(msg.content);
            if (msg.content.startsWith('[file]')) {
                const [url, filename] = msg.content.substring(6).split('|');
                content = `<a href="${escapeHtml(url)}" target="_blank">📎 ${escapeHtml(filename)}</a>`;
            }
            
            messageDiv.innerHTML = `
                <div>${content}</div>
                <div class="message-time">${formatTime(msg.created_at)}</div>
            `;
            
            this.messagesContainer.appendChild(messageDiv);
        });
        
        this.scrollToBottom();
    }

    showEmptyState() {
        this.messagesContainer.innerHTML = `
            <div class="empty-state">
                <div class="empty-state-icon">💬</div>
                <div class="empty-state-text">No messages yet. Start a conversation!</div>
            </div>
        `;
    }

    scrollToBottom() {
        this.messagesContainer.scrollTop = this.messagesContainer.scrollHeight;
    }

    startPolling() {
        // Poll for new messages every 3 seconds
        setInterval(() => this.loadMessages(), 3000);
    }
}

// Initialize chatbot when page loads
document.addEventListener('DOMContentLoaded', () => {
    new LibraryChatbot();
});
</script>

<?php include __DIR__ . '/_footer.php'; ?>