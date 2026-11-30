package main

import (
	"encoding/json"
	"errors"
	"fmt"
	"log"
	"net"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/gorilla/websocket"
)

const (
	writeWait      = 10 * time.Second
	pongWait       = 60 * time.Second
	pingPeriod     = (pongWait * 9) / 10
	maxMessageSize = 512 * 1024 // 512 KB for socket control frames
)

func hostWithoutPort(h string) string {
	h = strings.TrimSpace(h)
	if host, _, err := net.SplitHostPort(h); err == nil {
		return strings.ToLower(host)
	}
	return strings.ToLower(strings.Trim(h, "[]"))
}

var upgrader = websocket.Upgrader{
	ReadBufferSize:  1024,
	WriteBufferSize: 1024,
	// Allow native mobile clients (no Origin header) or same-host / localhost origins.
	CheckOrigin: func(r *http.Request) bool {
		origin := strings.TrimSpace(r.Header.Get("Origin"))
		if origin == "" {
			return true
		}
		u, err := url.Parse(origin)
		if err != nil || u.Host == "" {
			return false
		}
		originHost := hostWithoutPort(u.Host)
		if originHost == "localhost" || originHost == "127.0.0.1" || originHost == "::1" {
			return true
		}
		if strings.EqualFold(u.Host, r.Host) || originHost == hostWithoutPort(r.Host) {
			return true
		}
		if xfh := r.Header.Get("X-Forwarded-Host"); xfh != "" {
			firstHost := strings.TrimSpace(strings.Split(xfh, ",")[0])
			if strings.EqualFold(u.Host, firstHost) || originHost == hostWithoutPort(firstHost) {
				return true
			}
		}
		return false
	},
}

type Client struct {
	hub  *Hub
	conn *websocket.Conn
	user *User
	send chan []byte
	// active: the user is actually using this device (app in foreground /
	// portal tab visible). An extension is online while any client is active.
	// Guarded by hub.mu.
	active bool
}

type Hub struct {
	clients    map[string]map[*Client]bool // ext -> set of active clients
	broadcast  chan []byte
	register   chan *Client
	unregister chan *Client
	mu         sync.RWMutex
	// For upload signature verification (uploads.go); set by main.go.
	secretKey string
	// Where the uploaded files are, to remove a deleted message's attachment; set by main.go.
	uploadDir string
	// Where chat files are kept (local folder or S3); set by main.go. Nil:
	// the local uploadDir only.
	storage *Storage
	// When each extension last went offline (in memory, reset on restart).
	lastSeen map[string]time.Time
}

func NewHub() *Hub {
	return &Hub{
		clients:    make(map[string]map[*Client]bool),
		broadcast:  make(chan []byte),
		register:   make(chan *Client),
		unregister: make(chan *Client),
		lastSeen:   make(map[string]time.Time),
	}
}

// activeLocked reports whether ext has an active client; caller holds h.mu.
func (h *Hub) activeLocked(ext string) bool {
	for c := range h.clients[ext] {
		if c.active {
			return true
		}
	}
	return false
}

func (h *Hub) lastSeenLocked(ext string) string {
	if t, ok := h.lastSeen[ext]; ok {
		return t.Format(time.RFC3339)
	}
	return ""
}

// SetActive changes a client's active state and announces presence changes.
func (h *Hub) SetActive(c *Client, active bool) {
	h.mu.Lock()
	ext := c.user.Extension
	if _, ok := h.clients[ext][c]; !ok {
		h.mu.Unlock()
		return
	}
	before := h.activeLocked(ext)
	c.active = active
	after := h.activeLocked(ext)
	if before && !after {
		h.lastSeen[ext] = time.Now()
	}
	if before != after {
		h.broadcastPresenceLocked(ext, after, h.lastSeenLocked(ext))
	}
	h.mu.Unlock()
}

// deliverPending marks everything sent to ext so far as delivered (ext just
// connected) and updates the senders' receipts.
func (h *Hub) deliverPending(ext string) {
	convs, err := MarkAllDelivered(ext)
	if err != nil {
		log.Printf("[Hub] MarkAllDelivered(%s): %v", ext, err)
		return
	}
	for _, convID := range convs {
		h.PushReceipts(convID)
	}
}

// PushReceipts sends every participant of convID up to which message id the
// others have received and read ("receipts" event).
func (h *Hub) PushReceipts(convID int) {
	participants, err := GetParticipants(convID)
	if err != nil {
		return
	}
	for _, ext := range participants {
		readUpto, deliveredUpto, err := GetReceipts(convID, ext)
		if err != nil {
			continue
		}
		msg, _ := json.Marshal(map[string]interface{}{
			"event":           "receipts",
			"conversation_id": convID,
			"read_upto":       readUpto,
			"delivered_upto":  deliveredUpto,
		})
		h.SendToExtension(ext, msg)
	}
}

func (h *Hub) Run() {
	for {
		select {
		case client := <-h.register:
			h.mu.Lock()
			ext := client.user.Extension
			before := h.activeLocked(ext)
			if _, ok := h.clients[ext]; !ok {
				h.clients[ext] = make(map[*Client]bool)
			}
			h.clients[ext][client] = true
			after := h.activeLocked(ext)

			var onlineExts []string
			seenMap := map[string]string{}
			for e := range h.clients {
				if e != ext && h.activeLocked(e) {
					onlineExts = append(onlineExts, e)
				}
			}
			for e := range h.lastSeen {
				if e != ext && !h.activeLocked(e) {
					seenMap[e] = h.lastSeenLocked(e)
				}
			}
			remaining := len(h.clients[ext])
			if !before && after {
				h.broadcastPresenceLocked(ext, true, "")
			}

			// Sent even when the list is empty: the client uses the snapshot as
			// the full list and clears the old "online" entries it holds.
			if onlineExts == nil {
				onlineExts = []string{}
			}
			// Availability travels with the snapshot so a handset opening its channel
			// list draws Online and DND in one pass, instead of showing everyone
			// available and correcting itself as presence events trickle in.
			snapshotMsg, _ := json.Marshal(map[string]interface{}{
				"event":        "presence_snapshot",
				"extensions":   onlineExts,
				"last_seen":    seenMap,
				"availability": AvailabilityForAll(onlineExts),
			})
			select {
			case client.send <- snapshotMsg:
			default:
			}
			h.mu.Unlock()
			log.Printf("[WS] Client connected: %s (%s) [Total devices for ext: %d]",
				client.user.FullName, ext, remaining)
			go h.deliverPending(ext)

		case client := <-h.unregister:
			h.mu.Lock()
			ext := client.user.Extension
			if clients, ok := h.clients[ext]; ok {
				if _, ok := clients[client]; ok {
					before := h.activeLocked(ext)
					delete(clients, client)
					close(client.send)
					if len(clients) == 0 {
						delete(h.clients, ext)
						log.Printf("[WS] All devices disconnected for ext: %s", ext)
					}
					if before && !h.activeLocked(ext) {
						h.lastSeen[ext] = time.Now()
						h.broadcastPresenceLocked(ext, false, h.lastSeenLocked(ext))
					}
				}
			}
			h.mu.Unlock()
		}
	}
}

func (h *Hub) IsOnline(ext string) bool {
	h.mu.RLock()
	defer h.mu.RUnlock()
	return h.activeLocked(ext)
}

func (h *Hub) GetOnlineExtensions() []string {
	h.mu.RLock()
	defer h.mu.RUnlock()
	var list []string
	for ext := range h.clients {
		if h.activeLocked(ext) {
			list = append(list, ext)
		}
	}
	return list
}

func (h *Hub) broadcastPresenceLocked(ext string, isOnline bool, lastSeen string) {
	payload := map[string]interface{}{
		"event":        "presence",
		"extension":    ext,
		"is_online":    isOnline,
		"availability": AvailabilityFor(ext),
	}
	if lastSeen != "" {
		payload["last_seen"] = lastSeen
	}
	msg, _ := json.Marshal(payload)
	h.broadcastToAllLocked(msg)
}

// SetAvailability records that someone is taking push-to-talk, or is not, and tells
// everyone at once.
//
// The same column the mobile REST endpoint writes, so a handset that sets do-not-disturb
// over the socket and one that posts to /api/mobile/ptt.php end up in the same place and
// neither has a private idea of the person's state. Written before it is announced: a
// listener that acts on the broadcast and then reads the row back must not see the old
// value.
//
// An unknown state is ignored rather than stored. Availability is presence, not a lock, so
// a client sending nonsense should leave the person as they were, not take them off the air.
func (h *Hub) SetAvailability(ext, state string) {
	state = strings.ToLower(strings.TrimSpace(state))
	if state != "online" && state != "dnd" {
		return
	}
	if err := SaveAvailability(ext, state); err != nil {
		log.Printf("[Hub] SaveAvailability(%s, %s): %v", ext, state, err)
		return
	}
	h.mu.RLock()
	online := h.activeLocked(ext)
	seen := h.lastSeenLocked(ext)
	h.broadcastPresenceLocked(ext, online, seen)
	h.mu.RUnlock()
}

func (h *Hub) BroadcastToAll(msg []byte) {
	h.mu.RLock()
	defer h.mu.RUnlock()
	h.broadcastToAllLocked(msg)
}

func (h *Hub) broadcastToAllLocked(msg []byte) {
	for _, devMap := range h.clients {
		for c := range devMap {
			select {
			case c.send <- msg:
			default:
			}
		}
	}
}

// SendToExtension queues msg for every connected device of ext. It reports
// whether at least one device took it: a device whose send buffer is full
// drops the message, and that must not count as delivered.
func (h *Hub) SendToExtension(ext string, msg []byte) bool {
	h.mu.RLock()
	defer h.mu.RUnlock()
	queued := false
	for c := range h.clients[ext] {
		select {
		case c.send <- msg:
			queued = true
		default:
		}
	}
	return queued
}

func (h *Hub) BroadcastToConversation(convID int, msg []byte, excludeExt string) {
	participants, err := GetParticipants(convID)
	if err != nil {
		log.Printf("[Hub] Error fetching participants for conv %d: %v", convID, err)
		return
	}

	for _, ext := range participants {
		if excludeExt != "" && ext == excludeExt {
			continue
		}
		h.SendToExtension(ext, msg)
	}
}

type InMessage struct {
	Action         string `json:"action"`
	ConversationID int    `json:"conversation_id"`
	MsgType        string `json:"msg_type"` // text, image, file, audio
	Message        string `json:"message"`
	Content        string `json:"content"`
	AttachmentURL  string `json:"attachment_url"`
	FileName       string `json:"file_name"`
	FileSize       int    `json:"file_size"`
	MimeType       string `json:"mime_type"`
	LastMessageID  int64  `json:"last_message_id"`
	MessageID      int64  `json:"message_id"`
	ReplyTo        int64  `json:"reply_to"`
	IsTyping       bool   `json:"is_typing"`
	TargetExt      string `json:"target_ext"`
	Active         *bool  `json:"active"`
	DurationMs     int    `json:"duration_ms"`  // length of an audio or ptt clip
	Availability   string `json:"availability"` // "online" or "dnd", for set_availability
}

func (c *Client) readPump() {
	defer func() {
		c.hub.unregister <- c
		c.conn.Close()
	}()

	c.conn.SetReadLimit(maxMessageSize)
	_ = c.conn.SetReadDeadline(time.Now().Add(pongWait))
	c.conn.SetPongHandler(func(string) error {
		_ = c.conn.SetReadDeadline(time.Now().Add(pongWait))
		return nil
	})

	for {
		_, message, err := c.conn.ReadMessage()
		if err != nil {
			if websocket.IsUnexpectedCloseError(err, websocket.CloseGoingAway, websocket.CloseAbnormalClosure) {
				log.Printf("[WS] Read error for %s: %v", c.user.Extension, err)
			}
			break
		}

		var in InMessage
		if err := json.Unmarshal(message, &in); err != nil {
			log.Printf("[WS] Invalid JSON from %s: %v", c.user.Extension, err)
			continue
		}

		switch in.Action {
		case "ping":
			c.sendPong()

		case "send_message":
			c.handleSendMessage(&in)

		case "typing":
			c.handleTyping(&in)

		case "mark_read":
			c.handleMarkRead(&in)

		case "delete_message":
			c.handleDeleteMessage(&in)

		case "set_active":
			if in.Active != nil {
				c.hub.SetActive(c, *in.Active)
			}

		case "set_availability":
			c.hub.SetAvailability(c.user.Extension, in.Availability)
		}
	}
}

func (c *Client) sendPong() {
	pong, _ := json.Marshal(map[string]string{"event": "pong"})
	select {
	case c.send <- pong:
	default:
	}
}

// sendError is a rejected send: status is what the REST endpoint answers,
// the WebSocket path only logs it.
type sendError struct {
	status int
	msg    string
}

func (e *sendError) Error() string { return e.msg }

// SendMessage checks, stores and delivers a message from user: live over the
// WebSocket to every participant's devices, as a push notification to the
// other participants, then the receipts. It is the one send path behind both
// POST /api/messages and the "send_message" WebSocket action. The returned
// message is the sender's view (is_me, status "sent").
func (h *Hub) SendMessage(user *User, in *InMessage) (*Message, *sendError) {
	msgType := in.MsgType
	if msgType == "" {
		msgType = "text"
	}
	switch msgType {
	case "text", "image", "file", "audio":
	case "ptt":
		// A push-to-talk transmission is an audio clip that must have audio: there is no
		// such thing as an empty one, and a caption does not stand in for it. Checked here
		// rather than at the database so a malformed client gets 400 and not a row that
		// renders as a silent, unplayable bubble in everyone's channel history.
		if in.AttachmentURL == "" {
			return nil, &sendError{http.StatusBadRequest, "A push-to-talk message needs a recording."}
		}
	default:
		return nil, &sendError{http.StatusBadRequest, "Invalid message type."}
	}

	textMsg := in.Message
	if textMsg == "" && in.Content != "" {
		textMsg = in.Content
	}
	if len(textMsg) > 16384 {
		return nil, &sendError{http.StatusBadRequest, "Message is too long (max 16 KB)."}
	}
	if msgType == "text" && strings.TrimSpace(textMsg) == "" && in.AttachmentURL == "" {
		return nil, &sendError{http.StatusBadRequest, "Message cannot be empty."}
	}

	// CH-4: attachment_url may only be one of our own media paths and the sender's own upload
	if in.AttachmentURL != "" {
		if !validMediaURL(in.AttachmentURL) {
			return nil, &sendError{http.StatusBadRequest, "Invalid attachment_url format."}
		}
		if !attachmentOwnedBy(h.secretKey, in.AttachmentURL, user.Extension) {
			return nil, &sendError{http.StatusForbidden, "You may not attach this file."}
		}
	}

	convID := in.ConversationID

	// No conversation ID but a target extension: get or create the direct chat
	if convID <= 0 && in.TargetExt != "" {
		conv, err := GetOrCreateDirectConversation(user.Extension, in.TargetExt, user.Extension)
		if err != nil {
			if errors.Is(err, errNotChatUser) {
				return nil, &sendError{http.StatusBadRequest, errNotChatUser.Error() + "."}
			}
			log.Printf("[Hub] direct conversation %s -> %s: %v", user.Extension, in.TargetExt, err)
			return nil, &sendError{http.StatusInternalServerError, "Could not start the conversation."}
		}
		convID = conv.ID
	}
	if convID <= 0 {
		return nil, &sendError{http.StatusBadRequest, "conversation_id or target_ext is required."}
	}

	// CH-2: participant check (prevents IDOR)
	if isPart, err := IsParticipant(convID, user.Extension); err != nil || !isPart {
		return nil, &sendError{http.StatusForbidden, "You may not send messages to this conversation."}
	}

	// A reply must answer a message in this same conversation. A deleted
	// target still counts: the quote renders as deleted.
	if in.ReplyTo > 0 {
		ok, err := ReplyTargetInConversation(in.ReplyTo, convID)
		if err != nil {
			log.Printf("[Hub] reply target check (conversation %d): %v", convID, err)
			return nil, &sendError{http.StatusInternalServerError, "The message could not be saved."}
		}
		if !ok {
			return nil, &sendError{http.StatusBadRequest, "You can only reply to a message in this conversation."}
		}
	}

	saved, err := SaveMessage(convID, user.Extension, msgType, textMsg, in.AttachmentURL, in.FileName, in.FileSize, in.MimeType, in.ReplyTo)
	if err != nil {
		log.Printf("[Hub] message not saved (conversation %d): %v", convID, err)
		return nil, &sendError{http.StatusInternalServerError, "The message could not be saved."}
	}

	// Length is recorded after the fact and never gates delivery: the clip is already
	// stored and playable, and a lost duration only costs the figure shown beside it.
	if in.DurationMs > 0 && (msgType == "ptt" || msgType == "audio") {
		if err := SetMessageDuration(saved.ID, in.DurationMs); err != nil {
			log.Printf("[Hub] duration not saved (message %d): %v", saved.ID, err)
		} else {
			saved.DurationMs = in.DurationMs
		}
	}

	participants, _ := GetParticipants(convID)

	// The sender's own devices get it flagged as is_me
	saved.IsMe = true
	saved.Status = "sent"
	senderPayload, _ := json.Marshal(map[string]interface{}{
		"event": "new_message",
		"data":  saved,
	})
	h.SendToExtension(user.Extension, senderPayload)

	otherMsg := *saved
	otherMsg.IsMe = false
	otherMsg.Status = ""
	otherPayload, _ := json.Marshal(map[string]interface{}{
		"event": "new_message",
		"data":  &otherMsg,
	})

	conv, _ := GetConversationByID(convID)
	isGroup := conv != nil && conv.Type == "group"

	senderTitle := user.FullName
	if senderTitle == "" {
		senderTitle = "Extension " + user.Extension
	}
	bodyPreview := saved.Message
	if saved.MsgType == "image" {
		bodyPreview = "📷 [Photo]" // user-visible
	} else if saved.MsgType == "file" {
		bodyPreview = "📎 [Dosya] " + saved.FileName
	} else if saved.MsgType == "audio" {
		bodyPreview = "🎤 [Voice message]"
	}
	bodyPreview = truncateRunes(bodyPreview, 100)

	anyDelivered := false
	for _, ext := range participants {
		if ext == user.Extension {
			continue
		}
		if h.SendToExtension(ext, otherPayload) {
			_ = MarkDelivered(convID, ext, saved.ID)
			anyDelivered = true
		}

		// Push even when a device got it live: the mobile app may be in the background
		pushTitle := senderTitle
		pushBody := bodyPreview
		extra := map[string]string{
			"conversation_id":   strconv.Itoa(convID),
			"sender_ext":        user.Extension,
			"sender_name":       senderTitle,
			"msg_id":            strconv.FormatInt(saved.ID, 10),
			"msg_type":          saved.MsgType,
			"conversation_type": "direct",
		}
		if isGroup {
			pushTitle = conv.Title
			pushBody = fmt.Sprintf("%s: %s", senderTitle, bodyPreview)
			extra["conversation_type"] = "group"
			extra["group_title"] = conv.Title
		}
		TriggerFcmPush(ext, pushTitle, pushBody, "new_message", extra)
	}
	h.PushReceipts(convID)

	saved.IsMe = true
	if anyDelivered && (!isGroup || len(participants) <= 2) {
		saved.Status = "delivered"
	} else {
		saved.Status = "sent"
	}
	return saved, nil
}

func (c *Client) handleSendMessage(in *InMessage) {
	if _, err := c.hub.SendMessage(c.user, in); err != nil {
		log.Printf("[WS] Send from %s rejected: %s", c.user.Extension, err.msg)
	}
}

func (c *Client) handleTyping(in *InMessage) {
	if in.ConversationID <= 0 {
		return
	}
	// Same participant check as every other action: otherwise anyone could
	// send typing events into conversations they do not belong to.
	if isPart, _ := IsParticipant(in.ConversationID, c.user.Extension); !isPart {
		return
	}
	participants, _ := GetParticipants(in.ConversationID)
	out, _ := json.Marshal(map[string]interface{}{
		"event":           "typing",
		"conversation_id": in.ConversationID,
		"from_ext":        c.user.Extension,
		"from_name":       c.user.FullName,
		"is_typing":       in.IsTyping,
	})
	for _, ext := range participants {
		if ext != c.user.Extension {
			c.hub.SendToExtension(ext, out)
		}
	}
}

func (c *Client) handleMarkRead(in *InMessage) {
	if in.ConversationID <= 0 {
		return
	}
	isPart, _ := IsParticipant(in.ConversationID, c.user.Extension)
	if !isPart {
		return
	}
	_ = MarkConversationAsRead(in.ConversationID, c.user.Extension, in.LastMessageID)

	participants, _ := GetParticipants(in.ConversationID)
	out, _ := json.Marshal(map[string]interface{}{
		"event":           "messages_read",
		"conversation_id": in.ConversationID,
		"reader_ext":      c.user.Extension,
		"last_message_id": in.LastMessageID,
	})
	for _, ext := range participants {
		if ext != c.user.Extension {
			c.hub.SendToExtension(ext, out)
		}
	}
	c.hub.PushReceipts(in.ConversationID)
}

func (c *Client) writePump() {
	ticker := time.NewTicker(pingPeriod)
	defer func() {
		ticker.Stop()
		c.conn.Close()
	}()

	for {
		select {
		case message, ok := <-c.send:
			_ = c.conn.SetWriteDeadline(time.Now().Add(writeWait))
			if !ok {
				_ = c.conn.WriteMessage(websocket.CloseMessage, []byte{})
				return
			}

			w, err := c.conn.NextWriter(websocket.TextMessage)
			if err != nil {
				return
			}
			_, _ = w.Write(message)

			// Add queued messages to the current websocket frame
			n := len(c.send)
			for i := 0; i < n; i++ {
				_, _ = w.Write([]byte{'\n'})
				_, _ = w.Write(<-c.send)
			}

			if err := w.Close(); err != nil {
				return
			}

		case <-ticker.C:
			_ = c.conn.SetWriteDeadline(time.Now().Add(writeWait))
			if err := c.conn.WriteMessage(websocket.PingMessage, nil); err != nil {
				return
			}
		}
	}
}
