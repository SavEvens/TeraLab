// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package agent

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"syscall"
	"time"
	"unicode"
	"unicode/utf8"

	"github.com/SavEvens/TeraLab/agent/internal/capture"
	"github.com/SavEvens/TeraLab/agent/internal/config"
	"github.com/SavEvens/TeraLab/agent/internal/engine"
	"github.com/SavEvens/TeraLab/agent/internal/images"
	"github.com/SavEvens/TeraLab/agent/internal/network"
	"github.com/SavEvens/TeraLab/agent/internal/system"
	"github.com/SavEvens/TeraLab/agent/internal/token"
)

const maxRequestBody = 1 << 20

type apiError struct {
	Code    string `json:"code"`
	Message string `json:"message"`
}

type apiResponse struct {
	OK     bool      `json:"ok"`
	Result any       `json:"result,omitempty"`
	Error  *apiError `json:"error,omitempty"`
}

type nodeRequest struct {
	ID string `json:"id"`
}

type consoleRequest struct {
	NodeID string `json:"node_id"`
	// UserID is supplied by the API for the authenticated user. The UI must
	// never send it; the agent stores it for revocation and audit.
	UserID string `json:"user_id"`
}

type labEnsureRequest struct {
	LabID    string             `json:"lab_id"`
	Networks []labEnsureNetwork `json:"networks"`
}

// labEnsureNetwork is the lab.ensure payload contract. An absent type means
// "bridge" so older API callers that send only id and name keep working.
type labEnsureNetwork struct {
	ID     string `json:"id"`
	Name   string `json:"name"`
	Type   string `json:"type,omitempty"`
	Uplink string `json:"uplink,omitempty"`
}

var ensureIDPattern = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$`)

// parseEnsureNetworks validates the request shape before any host networking
// runs: unknown types, a host network without a binding, a binding on a
// non-host network and malformed ids/names are all client errors. The
// allowlist and host bridge state are checked later by the network manager.
func parseEnsureNetworks(payload labEnsureRequest) ([]network.Network, error) {
	specs := make([]network.Network, 0, len(payload.Networks))
	for _, entry := range payload.Networks {
		if !ensureIDPattern.MatchString(entry.ID) {
			return nil, errors.New("network id is required (1-64 alphanumeric, '.', '_' or '-' characters)")
		}
		// Name is informational for the agent and optional for older API
		// callers; a supplied name must still be a bounded, printable label.
		if entry.Name != "" && (utf8.RuneCountInString(entry.Name) > 128 ||
			strings.IndexFunc(entry.Name, unicode.IsControl) >= 0) {
			return nil, fmt.Errorf("network %q has an invalid name", entry.ID)
		}
		kind := entry.Type
		if kind == "" {
			kind = network.NetworkTypeBridge
		}
		switch kind {
		case network.NetworkTypeBridge, network.NetworkTypeOVS:
			if entry.Uplink != "" {
				return nil, fmt.Errorf(
					"network %q may not set an uplink unless its type is %q",
					entry.ID, network.NetworkTypeHost,
				)
			}
		case network.NetworkTypeHost:
			// Only the missing binding is a payload error here. Name shape,
			// allowlist membership and bridge state are checked by the network
			// layer as HostUplinkError -> HTTP 422.
			if entry.Uplink == "" {
				return nil, fmt.Errorf("network %q requires an uplink", entry.ID)
			}
		default:
			return nil, fmt.Errorf("network %q has unknown type %q", entry.ID, entry.Type)
		}
		specs = append(specs, network.Network{
			ID:     entry.ID,
			Name:   entry.Name,
			Type:   kind,
			Uplink: entry.Uplink,
		})
	}

	return specs, nil
}

// ensureLab is the narrow seam used by the HTTP contract tests. Production
// always calls the real engine manager; no test can touch host networking.
var ensureLab = func(manager *engine.Manager, labID string, networks []network.Network) (map[string]string, error) {
	return manager.EnsureLab(labID, networks)
}

type labCleanupRequest struct {
	LabID string `json:"lab_id"`
}

// cleanupStaleRequest carries the keep-set of labs that still exist. The body
// is optional: an absent or empty body leaves LabIDs nil, which keeps the
// node-level cleanup but leaves lab run directories alone.
type cleanupStaleRequest struct {
	LabIDs []string `json:"lab_ids"`
}

type imageInspectRequest struct {
	Path string `json:"path"`
}

func (s *Server) handleHealth(writer http.ResponseWriter, request *http.Request) {
	writeJSON(writer, http.StatusOK, apiResponse{
		OK: true,
		Result: map[string]any{
			"status":  "ok",
			"version": config.Version,
		},
	})
}

// systemStatusNode is the status-only view of a node. It adds the versioned
// image inventory list without serialising host paths on the ordinary node
// status route (engine.NodeInfo marks Images json:"-").
type systemStatusNode struct {
	engine.NodeInfo
	Images []string `json:"images"`
}

// systemStatusPayload extends the shared status payload with the versioned
// image inventory fields. The direct Nodes field dominates the embedded
// system.Status Nodes field in JSON encoding so each node carries its images.
type systemStatusPayload struct {
	*system.Status
	ImageInventoryVersion int                `json:"image_inventory_version,omitempty"`
	Nodes                 []systemStatusNode `json:"nodes"`
}

// buildSystemStatus adds the image inventory marker only when every tracked
// node has a known state and a complete, canonical image list. Unknown states,
// missing lists or unresolved paths omit the marker so image deletion fails
// closed instead of trusting a partial inventory.
func buildSystemStatus(status system.Status) systemStatusPayload {
	payload := systemStatusPayload{
		Status: &status,
		Nodes:  make([]systemStatusNode, 0, len(status.Nodes)),
	}
	complete := true
	for _, node := range status.Nodes {
		if node.State != "running" && node.State != "stopped" {
			complete = false
		}
		if !node.ImageInventoryComplete {
			complete = false
		}
		images := node.Images
		if images == nil {
			images = make([]string, 0)
			complete = false
		}
		payload.Nodes = append(payload.Nodes, systemStatusNode{
			NodeInfo: node,
			Images:   images,
		})
	}
	if complete {
		payload.ImageInventoryVersion = 1
	}

	return payload
}

func (s *Server) handleSystemStatus(writer http.ResponseWriter, request *http.Request) {
	ctx, cancel := context.WithTimeout(request.Context(), 5*time.Second)
	defer cancel()
	status := system.Collect(ctx, s.cfg, s.manager)
	writeJSON(writer, http.StatusOK, apiResponse{
		OK:     true,
		Result: buildSystemStatus(status),
	})
}

func (s *Server) handleNodeStart(writer http.ResponseWriter, request *http.Request) {
	var spec engine.Spec
	if err := readJSON(request, &spec); err != nil {
		writeError(writer, http.StatusBadRequest, "invalid_request", err.Error())
		return
	}

	info, err := s.manager.Start(spec)
	if err != nil {
		if errors.Is(err, engine.ErrEngineUnavailable) {
			writeError(writer, http.StatusServiceUnavailable, "engine_unavailable", err.Error())
			return
		}
		writeError(writer, http.StatusBadRequest, "start_failed", err.Error())
		return
	}

	writeJSON(writer, http.StatusOK, apiResponse{OK: true, Result: info})
}

func (s *Server) handleNodeStop(writer http.ResponseWriter, request *http.Request) {
	var payload nodeRequest
	if err := readJSON(request, &payload); err != nil {
		writeError(writer, http.StatusBadRequest, "invalid_request", err.Error())
		return
	}
	if err := s.manager.Stop(payload.ID); err != nil {
		writeError(writer, http.StatusNotFound, "not_found", err.Error())
		return
	}
	s.tokens.Revoke(payload.ID)

	writeJSON(writer, http.StatusOK, apiResponse{OK: true, Result: map[string]any{"state": "stopped"}})
}

func (s *Server) handleNodeWipe(writer http.ResponseWriter, request *http.Request) {
	var payload nodeRequest
	if err := readJSON(request, &payload); err != nil {
		writeError(writer, http.StatusBadRequest, "invalid_request", err.Error())
		return
	}
	if err := s.manager.Wipe(payload.ID); err != nil {
		writeError(writer, http.StatusBadRequest, "wipe_failed", err.Error())
		return
	}
	s.tokens.Revoke(payload.ID)

	writeJSON(writer, http.StatusOK, apiResponse{OK: true, Result: map[string]any{"state": "wiped"}})
}

func (s *Server) handleNodeStatus(writer http.ResponseWriter, request *http.Request) {
	id := request.URL.Query().Get("id")
	if id == "" {
		writeError(writer, http.StatusBadRequest, "invalid_request", "id is required")
		return
	}
	info, err := s.manager.Status(id)
	if err != nil {
		writeError(writer, http.StatusNotFound, "not_found", err.Error())
		return
	}

	writeJSON(writer, http.StatusOK, apiResponse{OK: true, Result: info})
}

func (s *Server) handleLabEnsure(writer http.ResponseWriter, request *http.Request) {
	var payload labEnsureRequest
	if err := readJSON(request, &payload); err != nil {
		writeError(writer, http.StatusBadRequest, "invalid_request", err.Error())
		return
	}
	if payload.LabID == "" {
		writeError(writer, http.StatusBadRequest, "invalid_request", "lab_id is required")
		return
	}
	specs, err := parseEnsureNetworks(payload)
	if err != nil {
		writeError(writer, http.StatusBadRequest, "invalid_request", err.Error())
		return
	}
	bridges, err := ensureLab(s.manager, payload.LabID, specs)
	if err != nil {
		// A rejected uplink is a caller error (422). ip/sysfs/OVS command
		// failures keep the existing 500 so an operator can tell an authored
		// binding mistake from a broken host.
		var invalid *network.HostUplinkError
		if errors.As(err, &invalid) {
			writeError(writer, http.StatusUnprocessableEntity, "invalid_host_uplink", err.Error())
			return
		}
		writeError(writer, http.StatusInternalServerError, "network_failed", err.Error())
		return
	}

	writeJSON(writer, http.StatusOK, apiResponse{OK: true, Result: map[string]any{
		"lab_id":  payload.LabID,
		"bridges": bridges,
	}})
}

func (s *Server) handleLabCleanup(writer http.ResponseWriter, request *http.Request) {
	var payload labCleanupRequest
	if err := readJSON(request, &payload); err != nil {
		writeError(writer, http.StatusBadRequest, "invalid_request", err.Error())
		return
	}
	if payload.LabID == "" {
		writeError(writer, http.StatusBadRequest, "invalid_request", "lab_id is required")
		return
	}
	removed, err := s.manager.CleanupLab(payload.LabID)
	if err != nil {
		writeError(writer, http.StatusInternalServerError, "network_failed", err.Error())
		return
	}

	writeJSON(writer, http.StatusOK, apiResponse{OK: true, Result: map[string]any{"removed": removed}})
}

func (s *Server) handleCleanupStale(writer http.ResponseWriter, request *http.Request) {
	serveCleanupStale(writer, request, s.manager.Reconcile)
}

// serveCleanupStale decodes the optional lab keep-set and reconciles. It takes
// the reconcile function so the decoding contract can be tested without a real
// run directory.
func serveCleanupStale(
	writer http.ResponseWriter,
	request *http.Request,
	reconcile func([]string) (engine.ReconcileResult, error),
) {
	var payload cleanupStaleRequest
	if err := readOptionalJSON(request, &payload); err != nil {
		writeError(writer, http.StatusBadRequest, "invalid_request", err.Error())
		return
	}
	result, err := reconcile(payload.LabIDs)
	if err != nil {
		writeError(writer, http.StatusInternalServerError, "reconcile_failed", err.Error())
		return
	}

	writeJSON(writer, http.StatusOK, apiResponse{OK: true, Result: result})
}

func (s *Server) handleEngines(writer http.ResponseWriter, request *http.Request) {
	ctx, cancel := context.WithTimeout(request.Context(), 5*time.Second)
	defer cancel()

	writeJSON(writer, http.StatusOK, apiResponse{OK: true, Result: system.Engines(ctx, s.cfg, s.manager)})
}

// handleDockerImages lists the container images already pulled on the agent
// host. A missing binary or an unreachable daemon is reported as 503 so the
// Inspector can explain why no docker image can be offered.
func (s *Server) handleDockerImages(writer http.ResponseWriter, request *http.Request) {
	images, err := s.manager.DockerImages(request.Context())
	if err != nil {
		// Manager.DockerImages reports every failure (missing binary,
		// unreachable daemon, failed listing) as ErrEngineUnavailable.
		writeError(writer, http.StatusServiceUnavailable, "engine_unavailable", err.Error())
		return
	}

	writeJSON(writer, http.StatusOK, apiResponse{OK: true, Result: map[string]any{"images": images}})
}

// handleCaptureOpen issues a one-shot stream capability or a desktop launch
// code. It never starts a capture process. All identifiers are validated by
// the trusted agent against live node state, not by the request.
func (s *Server) handleCaptureOpen(writer http.ResponseWriter, request *http.Request) {
	var payload capture.OpenRequest
	if err := readCaptureJSON(request, &payload); err != nil {
		writeError(writer, http.StatusBadRequest, "invalid_request", "invalid capture request")
		return
	}
	result, err := s.capture.Open(payload)
	if err != nil {
		writeCaptureError(writer, err, "open")
		return
	}
	writeJSON(writer, http.StatusOK, apiResponse{OK: true, Result: result})
}

// handleCaptureExchange validates the PKCE proof and returns the one-shot raw
// capability plus trusted audit metadata. Exchange failures stay generic.
func (s *Server) handleCaptureExchange(writer http.ResponseWriter, request *http.Request) {
	var payload capture.ExchangeRequest
	if err := readCaptureJSON(request, &payload); err != nil {
		writeError(writer, http.StatusBadRequest, "invalid_exchange", "invalid exchange request")
		return
	}
	result, err := s.capture.Exchange(payload)
	if err != nil {
		writeCaptureError(writer, err, "exchange")
		return
	}
	writeJSON(writer, http.StatusOK, apiResponse{OK: true, Result: result})
}

// handleCaptureStop verifies capture id, node, interface and owning user. A
// same-lab user cannot stop another user's capture.
func (s *Server) handleCaptureStop(writer http.ResponseWriter, request *http.Request) {
	var payload capture.StopRequest
	if err := readCaptureJSON(request, &payload); err != nil {
		writeError(writer, http.StatusBadRequest, "invalid_request", "invalid stop request")
		return
	}
	if err := s.capture.Stop(payload); err != nil {
		writeCaptureError(writer, err, "stop")
		return
	}
	writeJSON(writer, http.StatusOK, apiResponse{OK: true, Result: map[string]any{"state": "stopped"}})
}

// writeCaptureError maps capture failures to stable public codes. Internal
// details, capabilities, filters and program output never reach a response.
func writeCaptureError(writer http.ResponseWriter, err error, operation string) {
	switch {
	case errors.Is(err, capture.ErrInvalidRequest), errors.Is(err, capture.ErrInvalidCapability),
		errors.Is(err, capture.ErrInvalidLaunch), errors.Is(err, capture.ErrInvalidProof):
		code := "invalid_request"
		if operation == "exchange" {
			code = "invalid_exchange"
		}
		writeError(writer, http.StatusBadRequest, code, "capture request was rejected")
	case errors.Is(err, capture.ErrNotFound), errors.Is(err, capture.ErrOwnership):
		// Both look the same to a caller probing for another user's capture.
		writeError(writer, http.StatusNotFound, "not_found", "capture not found")
	case errors.Is(err, capture.ErrCapacity), errors.Is(err, capture.ErrUserCapacity),
		errors.Is(err, capture.ErrInterfaceCapacity):
		writeError(writer, http.StatusTooManyRequests, "capture_limit", "capture capacity is full")
	case errors.Is(err, capture.ErrUnavailable), errors.Is(err, capture.ErrProgramsMissing):
		writeError(writer, http.StatusServiceUnavailable, "capture_unavailable", "capture is unavailable")
	default:
		writeError(writer, http.StatusInternalServerError, "capture_failed", "capture request failed")
	}
}

// readCaptureJSON is strict: unknown fields, trailing JSON and oversized
// bodies are rejected before any capture state is touched.
func readCaptureJSON(request *http.Request, destination any) error {
	reader := io.LimitReader(request.Body, maxRequestBody+1)
	decoder := json.NewDecoder(reader)
	decoder.DisallowUnknownFields()
	if err := decoder.Decode(destination); err != nil {
		return err
	}
	if _, err := decoder.Token(); !errors.Is(err, io.EOF) {
		return errors.New("trailing JSON data")
	}
	return nil
}

func (s *Server) handleImageInspect(writer http.ResponseWriter, request *http.Request) {
	var payload imageInspectRequest
	if err := readJSON(request, &payload); err != nil {
		writeError(writer, http.StatusBadRequest, "invalid_request", err.Error())
		return
	}
	if payload.Path == "" {
		writeError(writer, http.StatusBadRequest, "invalid_request", "path is required")
		return
	}
	if s.cfg.VMUID == 0 && !s.cfg.AllowRootVM {
		writeError(writer, http.StatusServiceUnavailable, "engine_unavailable",
			"teralab-vm user is missing; refusing to run qemu-img as root")
		return
	}
	resolved, err := images.ResolveUnderAny(payload.Path, s.cfg.ImageRoots())
	if err != nil {
		writeError(writer, http.StatusBadRequest, "invalid_path", err.Error())
		return
	}
	ctx, cancel := context.WithTimeout(request.Context(), 30*time.Second)
	defer cancel()
	info, err := images.InspectAs(ctx, s.cfg.QEMUImg, resolved, images.Command{
		Credential: vmCredential(s.cfg),
		Env: []string{
			"PATH=/usr/local/bin:/usr/bin:/bin",
			"HOME=" + filepath.Dir(resolved),
			"LC_ALL=C",
		},
	})
	if err != nil {
		writeError(writer, http.StatusUnprocessableEntity, "invalid_image", err.Error())
		return
	}

	writeJSON(writer, http.StatusOK, apiResponse{OK: true, Result: info})
}

func (s *Server) handleConsoleOpen(writer http.ResponseWriter, request *http.Request) {
	var payload consoleRequest
	if err := readJSON(request, &payload); err != nil {
		writeError(writer, http.StatusBadRequest, "invalid_request", err.Error())
		return
	}
	if !validConsoleUserID(payload.UserID) {
		writeError(writer, http.StatusBadRequest, "invalid_request", "user_id is too long or contains control characters")
		return
	}
	info, err := s.manager.Status(payload.NodeID)
	if err != nil {
		writeError(writer, http.StatusNotFound, "not_found", err.Error())
		return
	}
	if info.State != "running" {
		writeError(writer, http.StatusConflict, "not_running", "node is not running")
		return
	}
	value, err := s.tokens.Issue(payload.NodeID, payload.UserID, token.DefaultTTL)
	if err != nil {
		switch {
		case errors.Is(err, token.ErrNodeCapacity), errors.Is(err, token.ErrCapacity):
			writeError(writer, http.StatusTooManyRequests, "console_token_limit", err.Error())
		default:
			writeError(writer, http.StatusInternalServerError, "token_failed", "cannot issue console token")
		}
		return
	}

	result := map[string]any{
		"kind":        info.Console,
		"token":       value,
		"subprotocol": token.SubprotocolPrefix + value,
		"expires_in":  int(token.DefaultTTL.Seconds()),
	}
	if port, ok := s.manager.TCPConsole(payload.NodeID); ok && info.Console != "vnc" {
		result["kind"] = "telnet"
		result["port"] = port
		result["ws_url"] = consoleWebSocketURL(s.cfg.ConsoleAddr, "/tcp")
		writeJSON(writer, http.StatusOK, apiResponse{OK: true, Result: result})
		return
	}
	if info.Console == "vnc" {
		port, password, ok := s.manager.VNC(payload.NodeID)
		if !ok {
			writeError(writer, http.StatusConflict, "not_running", "node has no vnc console")
			return
		}
		result["port"] = port
		result["password"] = password
		result["ws_url"] = consoleWebSocketURL(s.cfg.ConsoleAddr, "/vnc")
	} else {
		result["ws_url"] = consoleWebSocketURL(s.cfg.ConsoleAddr, "/ws")
	}

	writeJSON(writer, http.StatusOK, apiResponse{OK: true, Result: result})
}

// consoleWebSocketURL builds the endpoint the browser opens. The token is
// deliberately absent: it travels in Sec-WebSocket-Protocol so it never lands
// in access logs, browser history, or proxy caches.
func consoleWebSocketURL(addr, path string) string {
	return "ws://" + addr + path
}

// validConsoleUserID bounds the API-supplied user ID before it is retained in
// the token store and written to the agent log.
func validConsoleUserID(userID string) bool {
	if len(userID) > 128 {
		return false
	}
	for _, character := range userID {
		if character < 0x20 || character == 0x7f {
			return false
		}
	}

	return true
}

// vmCredential is the unprivileged engine identity for qemu-img. A zero UID
// means the VM user could not be resolved; the agent then refuses at start
// time rather than silently running image parsers as root. Supplementary
// groups match engine credentials: they include the shared image-store group
// when configured, omit unset ids and never repeat the primary gid.
func vmCredential(cfg config.Config) *syscall.Credential {
	if cfg.VMUID == 0 {
		return nil
	}

	groups := make([]uint32, 0, len(cfg.VMGroups)+1)
	seen := make(map[uint32]bool, len(cfg.VMGroups)+1)
	addGroup := func(gid uint32) {
		if gid == 0 || gid == cfg.VMGID || seen[gid] {
			return
		}
		seen[gid] = true
		groups = append(groups, gid)
	}
	for _, gid := range cfg.VMGroups {
		addGroup(gid)
	}
	addGroup(cfg.ImageGID)
	if len(groups) == 0 {
		groups = nil
	}

	return &syscall.Credential{Uid: cfg.VMUID, Gid: cfg.VMGID, Groups: groups}
}

func readJSON(request *http.Request, destination any) error {
	reader := io.LimitReader(request.Body, maxRequestBody+1)
	decoder := json.NewDecoder(reader)
	decoder.DisallowUnknownFields()
	if err := decoder.Decode(destination); err != nil {
		return err
	}

	return nil
}

// readOptionalJSON is readJSON for endpoints whose body may be omitted. An
// empty body leaves destination untouched instead of failing with io.EOF.
func readOptionalJSON(request *http.Request, destination any) error {
	reader := io.LimitReader(request.Body, maxRequestBody+1)
	decoder := json.NewDecoder(reader)
	decoder.DisallowUnknownFields()
	if err := decoder.Decode(destination); err != nil && !errors.Is(err, io.EOF) {
		return err
	}

	return nil
}

func writeJSON(writer http.ResponseWriter, status int, payload apiResponse) {
	body, err := json.Marshal(payload)
	if err != nil {
		// The payload types are plain structs; this only triggers on a bug.
		body = []byte(`{"ok":false,"error":{"code":"encode_failed","message":"cannot encode response"}}`)
		status = http.StatusInternalServerError
	}
	body = append(body, '\n')
	writer.Header().Set("Content-Type", "application/json; charset=utf-8")
	writer.Header().Set("Cache-Control", "no-store")
	// Set the length explicitly: writing the header before the body makes the
	// Go server use chunked encoding for large payloads, which the Unix-socket
	// PHP client does not decode.
	writer.Header().Set("Content-Length", strconv.Itoa(len(body)))
	writer.WriteHeader(status)
	_, _ = writer.Write(body)
}

func writeError(writer http.ResponseWriter, status int, code, message string) {
	writeJSON(writer, status, apiResponse{
		OK:    false,
		Error: &apiError{Code: code, Message: message},
	})
}
