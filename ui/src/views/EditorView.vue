<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<template>
  <section class="editor" :class="{ presentation, 'has-console': consoleOpen }" :data-load-state="loadState">
    <div v-if="loadState === 'loading'" class="editor-loading" role="status" aria-live="polite">Loading lab…</div>

    <div v-else-if="loadState === 'failed'" class="editor-failed" role="alert" data-test="editor-failed">
      <p>Could not load this lab.</p>
      <p v-if="error" class="error">{{ error }}</p>
      <div class="editor-failed-actions">
        <button class="editor-retry" data-test="editor-retry" @click="retryLoad">Retry</button>
        <router-link to="/labs" class="ed-back">← Back to Labs</router-link>
      </div>
    </div>

    <div v-if="editorReady" class="editor-frame">
      <header v-if="!presentation" class="ed-topbar" aria-label="Editor command bar">
        <router-link to="/labs" class="ed-back" aria-label="Back to Labs">
          <EditorIcon name="arrow-left" />
          <span>Back to Labs</span>
        </router-link>
        <div class="ed-title">
          <input v-model="labName" class="lab-name" aria-label="Lab name" :title="labName" @input="dirty = true" />
          <span :class="['save-state', { dirty: dirty || ramInvalid, conflict: Boolean(conflict), saving }]" role="status" aria-live="polite">{{ saveLabel }}</span>
        </div>
        <div class="ed-actions" role="toolbar" aria-label="Editor actions">
          <button type="button" class="ghost icon" :disabled="!canUndo" aria-label="Undo" title="Undo (Ctrl+Z)" @click="undo"><EditorIcon name="undo" /></button>
          <button type="button" class="ghost icon" :disabled="!canRedo" aria-label="Redo" title="Redo (Ctrl+Y)" @click="redo"><EditorIcon name="redo" /></button>
          <div class="mode-switch" role="group" aria-label="Workspace view">
            <button
              type="button"
              class="ghost mode-canvas"
              :class="{ active: !showTable }"
              :aria-pressed="!showTable ? 'true' : 'false'"
              aria-label="Canvas"
              title="Canvas view"
              @click="showTable = false"
            ><EditorIcon name="view" /><span>Canvas</span></button>
            <button
              type="button"
              class="ghost mode-table"
              :class="{ active: showTable }"
              :aria-pressed="showTable ? 'true' : 'false'"
              aria-label="Table"
              title="Table view"
              @click="showTable = true"
            ><EditorIcon name="grid" /><span>Table</span></button>
          </div>
          <EditorMenu
            label="Lab"
            aria-label="Lab actions"
            title="Lab actions: save, snapshots, source, apply, info and wipe"
            icon="lab"
            data-test="lab-menu"
            :items="labMenuItems"
          />
          <EditorMenu
            label="View"
            aria-label="View options"
            title="View options: canvas or table, grid, snap, minimap, inspector, presentation"
            icon="view"
            data-test="view-menu"
            :items="viewMenuItems"
          />
          <button type="button" class="ed-start-lab" title="Save and start the lab" @click="run('start')">
            <EditorIcon name="play" /><span>Start lab</span>
          </button>
          <button type="button" class="ghost ed-stop-lab" title="Save and stop the lab" @click="run('stop')">
            <EditorIcon name="stop" /><span>Stop lab</span>
          </button>
          <button
            type="button"
            class="ghost ai-assistant-button"
            data-test="open-assistant"
            :aria-expanded="isAssistantVisible ? 'true' : 'false'"
            aria-controls="ai-assistant-drawer"
            aria-label="AI Assistant"
            title="AI Assistant"
            @click="toggleAssistant"
          ><EditorIcon name="ai" /><span>AI</span></button>
        </div>
      </header>

      <div class="editor-workspace">
        <nav v-if="!presentation" class="ed-palette" aria-label="Add objects">
          <button
            type="button"
            class="palette-action add-node"
            aria-label="Add node"
            title="Add node from templates"
            @click="openTemplatePicker()"
          ><EditorIcon name="node" /><span>Node</span></button>
          <button
            type="button"
            class="palette-action add-link"
            aria-label="Add link"
            title="Add a link between two interfaces"
            @click="openLinkDialog()"
          ><EditorIcon name="link" /><span>Link</span></button>
          <button
            type="button"
            class="palette-action add-network"
            aria-label="Add network"
            title="Add a network object"
            @click="openNetworkPicker()"
          ><EditorIcon name="network" /><span>Network</span></button>
          <button
            type="button"
            class="palette-action add-text"
            aria-label="Add text annotation"
            title="Add a text annotation at the canvas centre"
            @click="addAnnotation('text')"
          ><EditorIcon name="text" /><span>Text</span></button>
          <button
            type="button"
            class="palette-action add-picture"
            aria-label="Add picture annotation"
            title="Add a picture annotation at the canvas centre"
            @click="addAnnotation('picture')"
          ><EditorIcon name="image" /><span>Picture</span></button>
        </nav>

        <div class="canvas">
      <VueFlow
        v-show="!showTable"
        v-model:nodes="nodes"
        v-model:edges="edges"
        :node-types="nodeTypes"
        :edge-types="edgeTypes"
        :min-zoom="0.2"
        :max-zoom="2.5"
        :snap-to-grid="snap"
        :snap-grid="[20, 20]"
        :selection-on-drag="true"
        :pan-on-drag="[1, 2]"
        :edges-updatable="false"
        connection-mode="loose"
        :connection-radius="68"
        :connect-on-click="false"
        :is-valid-connection="isValidLinkConnection"
        fit-view-on-init
        @connect="connect"
        @pane-context-menu="openPaneMenu"
        @node-context-menu="openNodeMenu"
        @edge-context-menu="openEdgeMenu"
        @node-click="selectNode"
        @node-drag-stop="onNodeDragStop"
        @pane-click="clearSelectionFromPane"
        @edges-change="edgesChanged"
        @move-end="saveViewport"
      >
        <Background v-if="showGrid" variant="lines" pattern-color="#1c2b55" :gap="26" />
        <!-- One unified viewport group: zoom in/out, current percentage,
             the single persistent Fit (existing 0.15 padding), and the
             interaction lock. -->
        <div class="viewport-controls vue-flow__controls vue-flow__panel" role="toolbar" aria-label="Canvas viewport">
          <button
            type="button"
            class="vue-flow__controls-button viewport-zoom-in"
            aria-label="Zoom in"
            title="Zoom in"
            @click="zoomIn()"
          ><EditorIcon name="zoom-in" /></button>
          <button
            type="button"
            class="vue-flow__controls-button viewport-zoom-out"
            aria-label="Zoom out"
            title="Zoom out"
            @click="zoomOut()"
          ><EditorIcon name="zoom-out" /></button>
          <output class="viewport-zoom" aria-label="Zoom level" data-test="zoom-level">{{ zoom }}%</output>
          <button
            type="button"
            class="vue-flow__controls-button viewport-fit"
            aria-label="Fit view"
            title="Fit view to the canvas with padding"
            @click="fit()"
          ><EditorIcon name="fit" /></button>
          <button
            type="button"
            class="vue-flow__controls-button viewport-lock"
            :aria-label="interactive ? 'Disable canvas interaction' : 'Enable canvas interaction'"
            :title="interactive ? 'Disable canvas interaction' : 'Enable canvas interaction'"
            :aria-pressed="interactive ? 'false' : 'true'"
            @click="toggleInteractive"
          ><EditorIcon :name="interactive ? 'lock' : 'unlock'" /></button>
        </div>
        <MiniMap v-if="showMinimap" position="bottom-right" :pannable="true" :zoomable="true" />
      </VueFlow>

      <div v-if="showTable" class="node-table">
        <table class="device-table">
          <thead><tr><th>Name</th><th>Type</th><th>Image</th><th>Ports</th><th>State</th></tr></thead>
          <tbody>
            <tr v-for="node in deviceNodes" :key="node.id" @click="selectFromTable(node)">
              <td>{{ node.data.name }}</td><td>{{ node.data.kind }}</td>
              <td>{{ node.data.image || '—' }}</td><td>{{ (node.data.interfaces || []).length }}</td>
              <td>
                <span :class="['state-pill', deviceState(node)]" :data-node-state="String(node.data.id)">
                  <span class="state-dot" aria-hidden="true"></span>{{ deviceState(node) }}
                </span>
              </td>
            </tr>
          </tbody>
        </table>
        <table class="network-table">
          <thead><tr><th>Network</th><th>Type</th><th>Attachments</th></tr></thead>
          <tbody>
            <tr v-for="network in networkNodes" :key="network.id" @click="selectFromTable(network)">
              <td>
                {{ network.data.name }}
                <span
                  v-if="network.data.collapsed"
                  class="badge direct-link"
                  title="Drawn as a direct device-to-device link"
                >direct link</span>
              </td><td>{{ network.data.type }}</td>
              <td>{{ network.data.attachments || 0 }}</td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-if="error" class="error banner" role="alert">{{ error }}</div>

      <!-- Cancelling the save-conflict dialog keeps the remote revision so the
           dismissed conflict stays recoverable without an autosave/PUT loop. -->
      <div v-if="editorReady && conflict && !conflictOpen" class="conflict-banner" role="status" data-test="conflict-banner">
        <span>Unresolved save conflict with remote revision {{ conflict.revision }}.</span>
        <button data-test="resolve-conflict" @click="openConflict">Resolve conflict</button>
      </div>

        </div>

        <aside
          v-show="!presentation && rightWorkspaceOpen"
          class="right-workspace"
          :class="{
            'ai-active': rightTab === 'ai' && assistantOpen,
            'inspector-active': rightTab === 'inspector' && inspectorOpen
          }"
          aria-label="Inspector and assistant panels"
        >
          <div class="right-workspace-head">
            <div class="right-tabs" role="tablist" aria-label="Workspace panels">
              <button
                id="right-tab-inspector"
                type="button"
                role="tab"
                class="right-tab"
                data-test="right-tab-inspector"
                :aria-selected="isInspectorVisible ? 'true' : 'false'"
                :tabindex="isInspectorVisible ? 0 : -1"
                aria-controls="right-panel-inspector"
                title="Inspector panel"
                @click="activateRightTab('inspector')"
                @keydown="onRightTabKeydown($event, 'inspector')"
              ><EditorIcon name="inspector" /><span>Inspector</span></button>
              <button
                id="right-tab-ai"
                type="button"
                role="tab"
                class="right-tab"
                data-test="right-tab-ai"
                :aria-selected="isAssistantVisible ? 'true' : 'false'"
                :tabindex="isAssistantVisible ? 0 : -1"
                aria-controls="right-panel-ai"
                title="AI Assistant panel"
                @click="activateRightTab('ai')"
                @keydown="onRightTabKeydown($event, 'ai')"
              ><EditorIcon name="ai" /><span>AI</span></button>
            </div>
            <button
              type="button"
              class="ghost icon right-close"
              aria-label="Close panel"
              title="Close active panel"
              @click="closeRightPanel"
            ><EditorIcon name="close" /></button>
          </div>
          <div
            id="right-panel-inspector"
            v-show="rightTab === 'inspector' && inspectorOpen"
            class="right-panel"
            role="tabpanel"
            aria-labelledby="right-tab-inspector"
          >
            <Inspector
              v-show="!selectedNetwork"
              class="floating-inspector"
              :node="inspectorNode"
              :templates="templates"
              :images="images"
              :docker-images="dockerImages"
              :docker-image-editable="canAdmin"
              :docker-image-suggestions="canListDockerImages"
              :ram-error="ramError"
              :collapsible="true"
              :controls="inspectorControls"
              :capture-ports="inspectorCapturePorts"
              :add-link-enabled="linkNodes.length >= 2"
              :attach-enabled="networkNodes.length > 0 && (inspectorNode?.data?.interfaces || []).length > 0"
              @update="updateNode"
              @delete="confirmDeleteNode"
              @ram-invalid="onRamInvalid"
              @ram-valid="onRamValid"
              @console="openNodeConsole"
              @config="downloadConfig"
              @ports="updatePorts"
              @template="applyTemplate"
              @collapse="collapseInspector"
              @start="nodeControl('start', inspectorNode)"
              @stop="nodeControl('stop', inspectorNode)"
              @wipe="confirmNodeWipe(inspectorNode)"
              @capture="(index) => openCaptureDialog(inspectorNode, index)"
              @add-link="openLinkDialog(inspectorNode?.id || '')"
              @attach="openAttachDialog({ nodeId: inspectorNode?.data?.id || '' })"
            />
            <NetworkInspector
              v-show="selectedNetwork"
              class="floating-inspector"
              :node="selectedNetwork"
              :can-admin="canAdmin"
              :uplinks="hostUplinks"
              :collapsible="true"
              :attach-enabled="linkNodes.length > 0"
              @update="updateNetwork"
              @bind="bindHostUplink"
              @delete="deleteNetwork"
              @collapse="collapseInspector"
              @attach="openAttachDialog({ networkId: selectedNetwork?.data?.id || '' })"
            />
          </div>
          <div
            id="right-panel-ai"
            v-show="rightTab === 'ai' && assistantOpen"
            class="right-panel"
            role="tabpanel"
            aria-labelledby="right-tab-ai"
          >
            <AiAssistantDrawer
              v-if="editorReady && assistantOpen"
              :lab-id="id"
              :lab-name="labName"
              :revision="Number(revision)"
              :dirty="dirty"
              :saving="assistantSaving"
              @close="closeAssistant({ restoreFocus: true })"
              @open-settings="assistantSettingsOpen = true"
              @save-and-refresh="saveAndRefreshAssistant"
              @open-fault="faultDialogOpen = true"
            />
          </div>
        </aside>
      </div>

      <footer v-if="!presentation" class="ed-status" aria-label="Workspace status">
        <div class="status-counts">
          <span><strong>{{ deviceNodes.length }}</strong> nodes</span>
          <span><strong>{{ networkNodes.length }}</strong> networks</span>
          <span><strong>{{ edges.length }}</strong> links</span>
          <span v-if="selectionCount">selected <strong>{{ selectionLabel }}</strong></span>
        </div>
        <div class="status-selection-actions" data-test="selection-actions">
          <button
            type="button"
            class="ghost duplicate-selection"
            data-test="duplicate-selection"
            :disabled="hostActionRestricted"
            :title="hostActionRestricted ? 'Duplicating a lab with a host network requires an administrator.' : 'Duplicate selected nodes'"
            @click="duplicateSelected"
          ><EditorIcon name="duplicate" /><span>Duplicate</span></button>
          <span v-if="hostActionRestricted" class="host-action-hint" data-test="duplicate-host-hint">
            A lab with a host network can only be duplicated by an administrator.
          </span>
          <button
            type="button"
            class="ghost paste-selection"
            data-test="paste-selection"
            :disabled="!clipboard?.length"
            title="Paste copied nodes"
            @click="pasteSelection"
          ><EditorIcon name="paste" /><span>Paste</span></button>
          <button
            type="button"
            class="ghost bulk-wipe"
            data-test="wipe-selected"
            :disabled="!selectionCount"
            title="Wipe the selected nodes' runtime state"
            @click="confirmBulkWipe"
          ><EditorIcon name="trash" /><span>Wipe selected</span></button>
        </div>
      </footer>

      <button v-if="presentation" type="button" class="presentation-exit" title="Exit presentation (Esc)" @click="presentation = false">
        <EditorIcon name="close" /><span>Exit presentation</span>
      </button>
    </div>

    <div v-if="editorReady && labInfoOpen" class="modal-backdrop" @click.self="closeLabInfo" @keydown.esc.stop.prevent="closeLabInfo">
      <div class="modal lab-info-dialog" data-test="lab-info-dialog" role="dialog" aria-modal="true" aria-label="Lab information" tabindex="-1">
        <div class="row ai-settings-dialog-head">
          <h2>Lab information</h2>
          <span class="spacer"></span>
          <button type="button" class="ghost" @click="closeLabInfo">Close</button>
        </div>
        <dl class="lab-info-list">
          <dt>Lab</dt><dd>{{ labName || 'Untitled lab' }}</dd>
          <dt>Revision</dt><dd data-test="lab-info-dialog-revision">revision {{ revision }}</dd>
          <dt>Source</dt><dd>{{ sourceSummary }}</dd>
          <template v-if="labFormat"><dt>Format</dt><dd>{{ labFormat }}</dd></template>
        </dl>
        <p v-if="composeNotice" class="composed-notice" data-test="lab-info-dialog-notice" :title="composeNoticeTitle">{{ composeNotice }}</p>
        <div class="row">
          <button type="button" class="ghost" @click="closeLabInfo">Close</button>
        </div>
      </div>
    </div>

    <div v-if="editorReady && showSnapshots" class="modal-backdrop" @click.self="closeSnapshots" @keydown.esc.stop.prevent="closeSnapshots">
      <div class="modal snapshot-modal" role="dialog" aria-modal="true" aria-label="Lab snapshots">
        <h2>Lab snapshots</h2>
        <p class="hint">Topology and configuration checkpoints. Runtime state is not included.</p>
        <p v-if="hostActionRestricted" class="error host-action-hint" data-test="restore-host-hint">
          Restoring a snapshot of a lab with a host network requires an administrator. The server also enforces this rule.
        </p>
        <form class="row" @submit.prevent="createSnapshot">
          <input v-model="snapshotName" placeholder="Snapshot name" aria-label="Snapshot name" required />
          <button type="submit">Create snapshot</button>
          <button type="button" class="ghost" @click="closeSnapshots">Close</button>
        </form>
        <table class="lab-table">
          <thead><tr><th>Name</th><th>Revision</th><th>Created</th><th></th></tr></thead>
          <tbody>
            <tr v-for="snapshot in snapshots" :key="snapshot.id">
              <td>{{ snapshot.name }}</td>
              <td>{{ snapshot.revision }}</td>
              <td>{{ new Date(snapshot.created_at * 1000).toLocaleString() }}</td>
              <td>
                <div class="row-actions">
                  <button
                    class="ghost restore-snapshot"
                    data-test="restore-snapshot"
                    :disabled="hostActionRestricted"
                    :title="hostActionRestricted ? 'Restoring a host network snapshot requires an administrator.' : undefined"
                    @click="restoreSnapshot(snapshot)"
                  >Restore</button>
                  <button class="danger" @click="deleteSnapshot(snapshot)">Delete</button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
        <p v-if="!snapshots.length" class="empty">No snapshots yet.</p>
      </div>
    </div>

    <TemplatePicker
      v-if="editorReady && templatePickerOpen"
      :templates="templates"
      :images="images"
      :engines="engines"
      :allowed-templates="allowedTemplates"
      @add="addFromPicker"
      @close="closeTemplatePicker"
    />

    <AddLinkDialog
      v-if="editorReady && linkDialog"
      :nodes="linkNodes"
      :networks="networkObjects"
      :initial-source="linkDialog.source"
      :initial-target="linkDialog.target"
      @create="createLink"
      @close="closeLinkDialog"
    />

    <NetworkPicker
      v-if="editorReady && networkPickerOpen"
      :can-admin="canAdmin"
      :uplinks="hostUplinks"
      :host-state="hostState"
      @add="addNetworks"
      @close="closeNetworkPicker"
    />

    <AttachNetworkDialog
      v-if="editorReady && attachDialog"
      :networks="networkObjects"
      :nodes="linkNodes"
      :initial-network="attachDialog.networkId"
      :initial-node="attachDialog.nodeId"
      @attach="attachInterface"
      @close="closeAttachDialog"
    />

    <ContextMenu
      v-if="editorReady && contextMenu"
      :key="contextMenu.id"
      :x="contextMenu.x"
      :y="contextMenu.y"
      :items="contextMenu.items"
      @close="closeContextMenu"
    />

    <CaptureStartDialog
      v-if="editorReady && captureDialog"
      :lab-id="props.id"
      :node="captureDialog.node"
      :index="captureDialog.index"
      :label="captureDialog.label"
      @start="startCaptureFromDialog"
      @close="closeCaptureDialog"
    />

    <ProjectImportDialog
      v-if="editorReady"
      :open="projectApplyOpen"
      mode="apply"
      :lab-id="id"
      :revision="Number(revision)"
      @close="projectApplyOpen = false"
      @applied="onYamlApplied"
    />

    <YamlSourcePanel
      v-if="editorReady"
      :open="yamlPanelOpen"
      :lab-id="id"
      :source="yamlSource?.text || ''"
      :filename="yamlSource?.name || 'lab.yaml'"
      :sha256="yamlSource?.sha256 || ''"
      :marker-revision="Number(yamlSource?.revision || 0)"
      :revision="Number(revision)"
      :node-states="nodeStates"
      :host-network-admin-only="hostActionRestricted"
      @applied="onYamlApplied"
      @close="yamlPanelOpen = false"
    />

    <ProjectWorkspacePanel
      v-if="editorReady"
      :open="projectWorkspaceOpen"
      :lab-id="id"
      :revision="Number(revision)"
      :node-states="nodeStates"
      :refresh-key="projectWorkspaceRefresh"
      @applied="onProjectWorkspaceApplied"
      @replace="openProjectReplace"
      @close="projectWorkspaceOpen = false"
    />

    <AiFaultChallengeDialog
      v-if="editorReady && faultDialogOpen"
      :open="faultDialogOpen"
      :lab-id="id"
      :lab-name="labName"
      :revision="Number(revision)"
      @close="faultDialogOpen = false"
      @open-lab="openFaultPracticeLab"
    />

    <div v-if="editorReady && assistantSettingsOpen" class="modal-backdrop" @click.self="assistantSettingsOpen = false">
      <div class="modal ai-settings-dialog" role="dialog" aria-modal="true" aria-label="AI and MCP settings">
        <div class="row ai-settings-dialog-head">
          <h2>AI &amp; MCP settings</h2>
          <span class="spacer"></span>
          <button type="button" class="ghost" @click="assistantSettingsOpen = false">Close</button>
        </div>
        <AiSettingsPanel embedded />
      </div>
    </div>

    <ProjectImportDialog
      v-if="editorReady && projectReplaceOpen"
      :open="projectReplaceOpen"
      mode="replace"
      :lab-id="id"
      :revision="Number(revision)"
      :project-revision="projectReplaceRevision"
      @close="projectReplaceOpen = false"
      @replaced="onProjectReplaced"
    />

    <div v-if="editorReady && conflict && conflictOpen" class="modal-backdrop" @keydown.esc.stop.prevent="cancelConflict">
      <div class="modal" role="dialog" aria-modal="true">
        <h2>Save conflict</h2>
        <p>The lab was changed elsewhere (remote revision {{ conflict.revision }}).</p>
        <div class="row">
          <button @click="reload">Reload remote</button>
          <button class="danger" @click="overwrite">Overwrite with mine</button>
          <button class="ghost" @click="cancelConflict">Cancel</button>
        </div>
      </div>
    </div>
  </section>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRouter } from 'vue-router'
import { VueFlow, useVueFlow } from '@vue-flow/core'
import { Background } from '@vue-flow/background'
import { MiniMap } from '@vue-flow/minimap'
import EditorIcon from '../components/EditorIcon.vue'
import EditorMenu from '../components/EditorMenu.vue'
import Inspector from '../components/Inspector.vue'
import LabNode from '../components/LabNode.vue'
import LinkEdge from '../components/LinkEdge.vue'
import NetworkNode from '../components/NetworkNode.vue'
import NetworkPicker from '../components/NetworkPicker.vue'
import AttachNetworkDialog from '../components/AttachNetworkDialog.vue'
import NetworkInspector from '../components/NetworkInspector.vue'
import TemplatePicker from '../components/TemplatePicker.vue'
import AddLinkDialog from '../components/AddLinkDialog.vue'
import ContextMenu from '../components/ContextMenu.vue'
import CaptureStartDialog from '../components/CaptureStartDialog.vue'
import YamlSourcePanel from '../components/YamlSourcePanel.vue'
import ProjectImportDialog from '../components/ProjectImportDialog.vue'
import ProjectWorkspacePanel from '../components/ProjectWorkspacePanel.vue'
import AiAssistantDrawer from '../components/AiAssistantDrawer.vue'
import AiFaultChallengeDialog from '../components/AiFaultChallengeDialog.vue'
import AiSettingsPanel from '../components/AiSettingsPanel.vue'
import TextNode from '../components/TextNode.vue'
import PictureNode from '../components/PictureNode.vue'
import { api } from '../api'
import { notify, progress, dismiss } from '../stores/toasts'
import { openConsole, consoleState } from '../stores/consoles'
import { captureState, startCapture } from '../stores/captures'
import {
  buildEdges,
  defaultNetworkIcon,
  defaultPortName,
  isAttachedNetworkId,
  networkNodeFromLab,
  nextFreePositions,
  nextNetworkId as nextTopologyNetworkId,
  nodeControls,
  nodeFromLab,
  portLabel,
  sanitizeLinks as sanitizeTopologyLinks,
  toPayload
} from '../topology'
import { session } from '../stores/session'
import {
  HOST_ADMIN_CHANGE_MESSAGE,
  hasHostNetwork,
  hostUplinksFrom,
  isHostNetwork
} from '../host-network'

const props = defineProps({ id: { type: String, required: true } })
const router = useRouter()

// Text and picture annotations are canvas objects, not engine nodes. Loaded
// labs may expose them with graph type `lab`, so classification checks both.
function isAnnotationKind(value) {
  const kind = String(value ?? '').toLowerCase()

  return kind === 'text' || kind === 'picture'
}
function isAnnotationNode(node) {
  return Boolean(node) && (isAnnotationKind(node.data?.kind) || isAnnotationKind(node.type))
}
function isDeviceNode(node) {
  return Boolean(node) && node.type === 'lab' && !isAnnotationNode(node)
}
const {
  screenToFlowCoordinate, fitView, getSelectedNodes, getViewport, setViewport, viewport,
  zoomIn, zoomOut, setInteractive, nodesDraggable, nodesConnectable, elementsSelectable
} = useVueFlow()

const nodeTypes = { lab: LabNode, text: TextNode, picture: PictureNode, network: NetworkNode }
const edgeTypes = { link: LinkEdge }
const nodes = ref([])
const edges = ref([])
const templates = ref([])
const images = ref([])
const engines = ref([])
const allowedTemplates = ref(null)
const dockerImages = ref([])
const selected = ref(null)
const revision = ref(1)
const labFormat = ref('')
const labExtensions = ref({})
const yamlPanelOpen = ref(false)
const projectApplyOpen = ref(false)
const projectWorkspaceOpen = ref(false)
const projectReplaceOpen = ref(false)
const projectReplaceRevision = ref(0)
const projectWorkspaceRefresh = ref(0)
const labName = ref('')
const dirty = ref(false)
const saving = ref(false)
const savedAt = ref(null)
const error = ref('')
// A rejected RAM draft is tied to the node that owns it. Selecting away,
// deleting that node or replacing the graph discards the draft and its block.
const ramError = ref('')
const ramInvalidNodeId = ref('')
// Conflict data and dialog visibility are deliberately separate: Cancel hides
// the dialog but keeps the last remote revision for the persistent Resolve
// control. Only Reload or a successful Overwrite clears `conflict` itself.
const conflict = ref(null)
const conflictOpen = ref(false)
const autosavePaused = ref(false)
const presentation = ref(false)
const inspectorOpen = ref(false)
const rightTab = ref('inspector')
const templatePickerOpen = ref(false)
const pickerPosition = ref(null)
const networkPickerOpen = ref(false)
const networkPickerPosition = ref(null)
const attachDialog = ref(null)
const linkDialog = ref(null)
// A lab is only editable after its complete load path has succeeded for the
// currently displayed route id. The initial revision/default graph is never
// proof that a lab exists.
const loadState = ref('loading') // 'loading' -> 'ready' | 'failed'
const loadedLabId = ref('')
const history = ref([])
const future = ref([])
const edgeMetadata = new Map()
const snap = ref(true)
const showGrid = ref(true)
const showTable = ref(false)
const showMinimap = ref(true)
const clipboard = ref(null)
const showSnapshots = ref(false)
const labInfoOpen = ref(false)
const snapshots = ref([])
const snapshotName = ref('')
const bulkAction = ref('start')
const nodeStates = ref({})
const contextMenu = ref(null)
const captureDialog = ref(null)
const assistantOpen = ref(false)
const assistantSettingsOpen = ref(false)
const assistantSaving = ref(false)
const faultDialogOpen = ref(false)
const zoom = computed(() => Math.round(((viewport.value?.zoom ?? 1)) * 100))
// The canvas is interactive while any one interaction is enabled. The control
// button mirrors that state so its name describes the action it will perform.
const interactive = computed(() => nodesDraggable.value || nodesConnectable.value || elementsSelectable.value)
function toggleInteractive() { setInteractive(!interactive.value) }
const rightWorkspaceOpen = computed(() => inspectorOpen.value || assistantOpen.value)
// Capture tabs share the console dock and its canvas offset.
const consoleOpen = computed(() => consoleState.tabs.length > 0 || captureState.tabs.length > 0)
const editorReady = computed(() => loadState.value === 'ready' && loadedLabId.value === props.id)
const isGuest = computed(() => session.user?.guest === true)
const canAdmin = computed(() => session.user?.role === 'admin')
// GET /docker/images is administrator-only. Non-admins neither request the
// suggestion list nor offer a free-text override; they inherit the image the
// administrator configured on the selected template.
const canListDockerImages = canAdmin
// GET /api/v2/system/host is administrator-only. Editors never request it; the
// admin picker and inspector share the small allowlist it returns.
const hostUplinks = ref([])
const hostState = ref('')
const selectionCount = computed(() => getSelectedNodes.value.length || (selected.value ? 1 : 0))
const selectionLabel = computed(() => {
  const selectedNodes = getSelectedNodes.value.length
    ? getSelectedNodes.value
    : (selected.value ? [selected.value] : [])
  if (selectedNodes.length === 1) return selectedNodes[0]?.data?.name || selectedNodes[0]?.id || ''
  return selectedNodes.length ? `${selectedNodes.length} selected` : ''
})
const canUndo = computed(() => history.value.length > 0)
const canRedo = computed(() => future.value.length > 0)
// The block is live only while the node holding the invalid draft is selected.
const ramInvalid = computed(() => ramInvalidNodeId.value !== ''
  && String(selected.value?.id ?? '') === String(ramInvalidNodeId.value))
const saveLabel = computed(() => {
  if (saving.value) return 'Saving…'
  if (conflict.value && (dirty.value || ramInvalid.value || conflictOpen.value)) return 'Conflict — unsaved changes'
  if (dirty.value || ramInvalid.value) return 'Unsaved changes'
  return savedAt.value ? `Saved ${savedAt.value.toLocaleTimeString()}` : 'Saved'
})
const linkNodes = computed(() => nodes.value.filter((node) => isDeviceNode(node)))
const networkNodes = computed(() => nodes.value.filter((node) => node.type === 'network'))
const deviceNodes = computed(() => nodes.value.filter((node) => node.type !== 'network'))
// Only the API's runtime state is shown in Table. A running but not-yet-ready
// node is still `running`; a missing/failed status request is `unknown`.
function deviceState(node) {
  return nodeStates.value[String(node.data.id)] || 'unknown'
}
const networkObjects = computed(() => networkNodes.value.map((node) => ({
  id: node.data.id,
  name: node.data.name,
  type: node.data.type,
  attachments: Math.max(0, Number(node.data.attachments) || 0),
  collapsed: node.hidden === true || node.data.collapsed === true
})))
// Host-bound labs stay editable for their ordinary objects, but creating a new
// binding, duplicating the lab or restoring a snapshot stays administrator-only.
// The UI only explains the rule; the API remains authoritative.
const hostActionRestricted = computed(() => !canAdmin.value && hasHostNetwork(nodes.value))
const selectedNetwork = computed(() => (selected.value?.type === 'network' ? selected.value : null))
// The device Inspector never receives a network node; NetworkInspector owns it.
const inspectorNode = computed(() => (selectedNetwork.value ? null : selected.value))
const yamlSource = computed(() => labExtensions.value?.source || null)
const composeMetadata = computed(() => (
  labExtensions.value?.compose && typeof labExtensions.value.compose === 'object'
    ? labExtensions.value.compose
    : null
))
const composeNotice = computed(() => {
  const compose = composeMetadata.value
  if (!compose) return ''
  const parts = ['Composed YAML project']
  if (compose.project_revision) parts.push(`project rev ${compose.project_revision}`)
  if (compose.applied_revision) parts.push(`applied lab rev ${compose.applied_revision}`)
  if (Array.isArray(compose.allocations) && compose.allocations.length) {
    parts.push(`${compose.allocations.length} allocations`)
  }
  return parts.join(' · ')
})
const composeNoticeTitle = computed(() => {
  if (!composeNotice.value) return ''
  return `${composeNotice.value} · EVE-NG exports strip allocation history; keep teralab.lock.yaml in the project to restore exact allocations.`
})
const sourceSummary = computed(() => {
  const compose = composeMetadata.value
  if (compose) {
    const root = compose.root || compose.source?.name || compose.definition_id || 'project'
    return `Project source · ${root}`
  }
  if (yamlSource.value) return `YAML source · ${yamlSource.value.name || 'lab.yaml'}`
  return 'No external source (canvas lab)'
})
const labInfoDetail = computed(() => {
  const parts = [sourceSummary.value]
  if (labFormat.value) parts.push(`format ${labFormat.value}`)
  if (composeNotice.value) parts.push(composeNotice.value)
  return parts.join(' · ')
})
const inspectorNodeState = computed(() => (
  isDeviceNode(inspectorNode.value)
    ? nodeStates.value[String(inspectorNode.value.data.id)] || ''
    : ''
))
const inspectorControls = computed(() => (
  isDeviceNode(inspectorNode.value) ? nodeControls(inspectorNodeState.value) : null
))
const inspectorCapturePorts = computed(() => {
  const node = inspectorNode.value
  if (!isDeviceNode(node) || inspectorNodeState.value !== 'running') return []
  const hasZeroNetwork = networkNodes.value.some((network) => String(network.data.id) === '0')
  return (node.data.interfaces || []).map((iface, index) => {
    const connected = isAttachedNetworkId(iface.network_id, hasZeroNetwork)
    return {
      index,
      label: portLabel(node, index),
      disabled: !connected,
      hint: connected ? `Capture traffic on ${portLabel(node, index)}` : 'not connected'
    }
  })
})
const isInspectorVisible = computed(() => inspectorOpen.value && rightTab.value === 'inspector')
const isAssistantVisible = computed(() => assistantOpen.value && rightTab.value === 'ai')
const labMenuItems = computed(() => {
  const items = [
    {
      label: 'Save',
      icon: 'save',
      shortcut: 'Ctrl+S',
      dataTest: 'lab-save',
      action: () => { save().catch(() => {}) }
    },
    { separator: true },
    {
      label: 'Snapshots',
      icon: 'snapshots',
      dataTest: 'lab-snapshots',
      action: () => { void openSnapshots() }
    }
  ]
  if (yamlSource.value?.text && !composeMetadata.value) {
    items.push({
      label: 'YAML source',
      icon: 'code',
      class: 'yaml-source-button',
      dataTest: 'lab-yaml-source',
      title: 'Edit YAML source',
      action: () => { yamlPanelOpen.value = true }
    })
  }
  if (composeMetadata.value) {
    items.push({
      label: 'Project source',
      icon: 'folder',
      class: 'project-workspace-button',
      dataTest: 'open-project-workspace',
      title: 'View or edit the stored project source',
      action: () => { projectWorkspaceOpen.value = true }
    })
  }
  if (!isGuest.value) {
    items.push({
      label: 'Apply project',
      icon: 'upload',
      class: 'project-apply-button',
      dataTest: 'open-project-apply',
      title: 'Upload a project folder and apply it',
      action: () => { projectApplyOpen.value = true }
    })
  }
  items.push({ separator: true })
  items.push({
    info: true,
    icon: 'info',
    label: 'Lab information',
    value: `rev ${revision.value}`,
    detail: labInfoDetail.value,
    notice: composeNotice.value,
    noticeTitle: composeNoticeTitle.value,
    title: `${labName.value} · rev ${revision.value} · ${labInfoDetail.value}`,
    dataTest: 'lab-info',
    action: openLabInfo
  })
  items.push({ separator: true })
  items.push({
    label: 'Wipe lab',
    icon: 'trash',
    danger: true,
    class: 'lab-wipe',
    dataTest: 'wipe-lab',
    title: 'Stop and wipe the lab runtime state and disks',
    action: confirmLabWipe
  })
  return items
})
const viewMenuItems = computed(() => [
  { label: 'Canvas', icon: 'view', radio: true, checked: !showTable.value, dataTest: 'view-canvas', action: () => { showTable.value = false } },
  { label: 'Table', icon: 'grid', radio: true, checked: showTable.value, dataTest: 'view-table', action: () => { showTable.value = true } },
  { separator: true },
  { label: 'Grid', icon: 'grid', checked: showGrid.value, dataTest: 'view-grid', action: () => { showGrid.value = !showGrid.value } },
  { label: 'Snap', icon: 'snap', checked: snap.value, dataTest: 'view-snap', action: () => { snap.value = !snap.value } },
  { label: 'Minimap', icon: 'map', checked: showMinimap.value, dataTest: 'view-minimap', action: () => { showMinimap.value = !showMinimap.value } },
  {
    label: 'Inspector',
    icon: 'inspector',
    checked: isInspectorVisible.value,
    dataTest: 'view-inspector',
    action: () => {
      if (isInspectorVisible.value) {
        inspectorOpen.value = false
        if (assistantOpen.value) rightTab.value = 'ai'
      } else {
        inspectorOpen.value = true
        rightTab.value = 'inspector'
      }
    }
  },
  { separator: true },
  { label: 'Presentation', icon: 'presentation', dataTest: 'view-presentation', action: () => { presentation.value = true } }
])
let contextMenuReturnFocus = null
let contextMenuSeq = 0
let autosaveTimer = null
let suppressWatch = true
let loadGeneration = 0
const jobPollTimers = new Set()
// Canonical persisted state at the last successful load/save. Vue Flow adds
// render-only fields to nodes; only the server payload may decide dirtiness.
let cleanBaseline = ''
// Baseline for the in-flight invalid RAM draft: when it is discarded, only a
// real change since that point should keep the editor dirty and autosave it.
let ramDraftBaseline = null
let dirtyBeforeRamInvalid = false

function snapshot() {
  return JSON.parse(JSON.stringify({ nodes: nodes.value, name: labName.value }))
}

function record() {
  history.value.push(snapshot())
  if (history.value.length > 50) history.value.shift()
  future.value = []
}

function clearJobPollTimers() {
  for (const poll of jobPollTimers) window.clearInterval(poll)
  jobPollTimers.clear()
}

// Discard a rejected RAM draft together with its save block. The Inspector
// resets its visible value from the node whenever the selection or node data
// changes, so clearing the error here cannot leave a stale field behind.
function scheduleAutosave() {
  if (!editorReady.value || suppressWatch || conflict.value || conflictOpen.value || autosavePaused.value || saving.value) return
  window.clearTimeout(autosaveTimer)
  const generation = loadGeneration
  const labId = loadedLabId.value
  autosaveTimer = window.setTimeout(() => {
    if (generation !== loadGeneration || props.id !== labId || loadedLabId.value !== labId) return
    if (dirty.value && !conflict.value && !conflictOpen.value && !autosavePaused.value) save({ silent: true }).catch(() => {})
  }, 1000)
}

// The revision is pinned: it is server bookkeeping and must never dirty a lab
// whose persisted fields have not changed. This is the same serializer the API
// receives, so fields Vue Flow owns cannot influence dirty state.
function canonicalState() {
  return JSON.stringify(toPayload(labName.value, 0, nodes.value))
}

function markClean() {
  cleanBaseline = canonicalState()
  dirty.value = false
}

function commitSaved(sentCanonical) {
  cleanBaseline = sentCanonical
  dirty.value = canonicalState() !== cleanBaseline
  if (dirty.value) scheduleAutosave()
}

function clearRamDraft({ reschedule = true } = {}) {
  const hadDraft = ramInvalidNodeId.value !== ''
  if (ramError.value && error.value === ramError.value) error.value = ''
  ramInvalidNodeId.value = ''
  ramError.value = ''
  if (hadDraft) {
    // An invalid draft alone is not a real edit. Restore the previous dirty
    // state unless something else changed while it was held.
    const changedSince = ramDraftBaseline === null || JSON.stringify(snapshot()) !== ramDraftBaseline
    dirty.value = dirtyBeforeRamInvalid || changedSince
    ramDraftBaseline = null
  }
  if (!conflict.value) {
    autosavePaused.value = false
    if (reschedule && dirty.value) scheduleAutosave()
  }
}

// Inspect the draft owner explicitly for data mutations that make the
// Inspector reset its visible RAM value (kind/template defaults).
function clearInvalidDraftFor(node) {
  if (node && ramInvalidNodeId.value !== '' && String(node.id) === ramInvalidNodeId.value) clearRamDraft()
}

function markRamInvalid(message) {
  // Repeated commits for the same node (same or different invalid text) keep
  // the original baseline; only the visible message changes.
  const owner = String(selected.value?.id ?? '')
  if (owner !== '' && ramInvalidNodeId.value === owner) {
    ramError.value = message
    return
  }
  dirtyBeforeRamInvalid = dirty.value
  ramDraftBaseline = JSON.stringify(snapshot())
  ramInvalidNodeId.value = owner
  ramError.value = message
  dirty.value = true
  autosavePaused.value = true
  window.clearTimeout(autosaveTimer)
}

function restore(state) {
  clearRamDraft({ reschedule: false })
  nodes.value = JSON.parse(JSON.stringify(state.nodes))
  labName.value = state.name
  sanitizeLinks()
  dirty.value = true
}

function undo() {
  if (!editorReady.value || !history.value.length) return
  future.value.push(snapshot())
  restore(history.value.pop())
}

function redo() {
  if (!editorReady.value || !future.value.length) return
  history.value.push(snapshot())
  restore(future.value.pop())
}

function nextNetworkId() {
  return nextTopologyNetworkId(networkNodes.value.map((node) => ({ id: node.data.id })))
}

// Refresh the attachment badge on every network node and rebuild the spokes.
// A collapsed bridge/OVS network hides its graph node and is drawn as one
// direct edge. Called on load, after link changes and on node-drag stop so edge
// direction and the port tags follow the authoritative node positions.
function rebuildEdges() {
  const counts = new Map()
  for (const node of nodes.value) {
    if (node.type === 'network') continue
    for (const iface of node.data.interfaces || []) {
      const networkId = String(iface.network_id ?? '')
      if (!networkId) continue
      counts.set(networkId, (counts.get(networkId) || 0) + 1)
    }
  }
  for (const node of nodes.value) {
    if (node.type === 'network') node.data.attachments = counts.get(String(node.data.id)) || 0
  }
  const built = buildEdges(nodes.value)
  for (const node of nodes.value) {
    if (node.type !== 'network') continue
    node.hidden = built.directNetworks.has(String(node.data.id))
    node.data.collapsed = node.hidden
  }
  edges.value = built.edges
  edgeMetadata.clear()
  for (const edge of built.edges) {
    edgeMetadata.set(edge.id, {
      networkId: edge.data.networkId,
      collapsed: edge.data.collapsed === true,
      nodeId: edge.data.nodeId,
      portIndex: edge.data.portIndex,
      sourceNodeId: edge.data.sourceNodeId,
      sourcePortIndex: edge.data.sourcePortIndex,
      targetNodeId: edge.data.targetNodeId,
      targetPortIndex: edge.data.targetPortIndex
    })
  }
}

function onNodeDragStop() {
  rebuildEdges()
}

// Local container images are only suggestions for the Inspector. Docker may be
// unavailable on this host, which must not stop the lab from opening.
async function loadDockerImages() {
  if (!canListDockerImages.value) return []
  try {
    return (await api.dockerImages())?.data || []
  } catch {
    return []
  }
}

async function loadNodeStates(targetId = loadedLabId.value || props.id, generation = loadGeneration) {
  if (generation !== loadGeneration || props.id !== targetId) return
  try {
    const response = await api.labNodes(targetId)
    if (generation !== loadGeneration || props.id !== targetId) return
    const entries = (response?.data?.nodes || []).map((node) => [String(node.node_id), node.state])
    nodeStates.value = Object.fromEntries(entries)
  } catch {
    if (generation !== loadGeneration || props.id !== targetId) return
    // Node state is advisory. Forget what we had so the menus fall back to
    // offering every control instead of trusting a stale snapshot.
    nodeStates.value = {}
  }
}

// The admin-only host status supplies the uplink allowlist. A failed probe is
// advisory here: the picker shows its own inline error instead of hiding the
// form, and the API still fails closed when a binding is saved or started.
async function loadHostUplinks(generation = loadGeneration, targetId = props.id) {
  if (generation !== loadGeneration || props.id !== targetId) return
  if (!canAdmin.value || typeof api.host !== 'function') {
    hostUplinks.value = []
    hostState.value = ''
    return
  }
  try {
    const uplinks = hostUplinksFrom((await api.host())?.data)
    if (generation !== loadGeneration || props.id !== targetId) return
    hostUplinks.value = uplinks
    hostState.value = uplinks.length ? '' : 'empty'
  } catch {
    if (generation !== loadGeneration || props.id !== targetId) return
    hostUplinks.value = []
    hostState.value = 'unreachable'
  }
}

// The picker needs the agent's engine report to tell image-less engines (VPCS)
// from templates that still need a mapped image. Advisory like node state: a
// failed probe leaves the historical image-based grouping in place.
async function loadEngines() {
  try {
    const response = await api.engines()
    return Array.isArray(response?.data) ? response.data : []
  } catch {
    return []
  }
}

// Demo guests see the picker grouped by the health allowlist so the policy is
// visible before the API rejects an add. Health is advisory for authoring: a
// failed request leaves the picker unfiltered rather than blocking an editor.
async function loadTemplateAllowlist() {
  if (!isGuest.value) return
  try {
    const health = await api.health()
    const allowed = health?.demo?.templates
    // An empty array is a real policy (no template is allowed); only a
    // missing or malformed value falls back to the unfiltered picker.
    allowedTemplates.value = Array.isArray(allowed) ? allowed.map(String) : null
  } catch {
    allowedTemplates.value = null
  }
}

// Reset every piece of lab-owned state before an (re)load so a retry cannot
// inherit a graph, draft, history, timer or revision from a failed attempt or
// another lab.
function resetLoad() {
  clearRamDraft({ reschedule: false })
  window.clearTimeout(autosaveTimer)
  autosaveTimer = null
  clearJobPollTimers()
  loadState.value = 'loading'
  suppressWatch = true
  loadedLabId.value = ''
  nodes.value = []
  edges.value = []
  selected.value = null
  revision.value = 1
  labFormat.value = ''
  labName.value = ''
  labExtensions.value = {}
  templates.value = []
  images.value = []
  engines.value = []
  dockerImages.value = []
  hostUplinks.value = []
  hostState.value = ''
  error.value = ''
  dirty.value = false
  cleanBaseline = ''
  history.value = []
  future.value = []
  nodeStates.value = {}
  snapshots.value = []
  snapshotName.value = ''
  conflict.value = null
  conflictOpen.value = false
  autosavePaused.value = false
  saving.value = false
  savedAt.value = null
  templatePickerOpen.value = false
  pickerPosition.value = null
  linkDialog.value = null
  networkPickerOpen.value = false
  networkPickerPosition.value = null
  attachDialog.value = null
  captureDialog.value = null
  contextMenu.value = null
  contextMenuReturnFocus = null
  inspectorOpen.value = false
  rightTab.value = 'inspector'
  assistantOpen.value = false
  assistantSettingsOpen.value = false
  assistantSaving.value = false
  faultDialogOpen.value = false
  yamlPanelOpen.value = false
  projectApplyOpen.value = false
  projectWorkspaceOpen.value = false
  projectReplaceOpen.value = false
  projectReplaceRevision.value = 0
  showSnapshots.value = false
  labInfoOpen.value = false
}

async function load() {
  const generation = ++loadGeneration
  const labId = props.id
  const current = () => generation === loadGeneration && props.id === labId
  resetLoad()
  try {
    // The lab must resolve first: no template/image request and no editable
    // controls for an id the API does not recognise.
    const data = (await api.lab(labId)).data
    if (!current()) return
    labName.value = data.name
    revision.value = data.revision || 1
    labFormat.value = data.format || ''
    labExtensions.value = data.extensions && typeof data.extensions === 'object' ? data.extensions : {}
    const graph = (data.node_list || []).map(nodeFromLab)
    const occupied = graph.map((node) => node.id)
    ;(data.network_list || []).forEach((network, index) => {
      const mapped = networkNodeFromLab(network, index, graph, occupied)
      occupied.push(mapped.id)
      graph.push(mapped)
    })
    nodes.value = graph
    sanitizeLinks()
    showMinimap.value = nodes.value.length <= 80
    rebuildEdges()
    const loadedTemplates = (await api.templates()).data
    if (!current()) return
    templates.value = loadedTemplates
    const loadedImages = (await api.images()).data
    if (!current()) return
    images.value = loadedImages
    const loadedEngines = await loadEngines()
    if (!current()) return
    engines.value = loadedEngines
    const loadedDockerImages = await loadDockerImages()
    if (!current()) return
    dockerImages.value = loadedDockerImages
    await loadHostUplinks(generation, labId)
    if (!current()) return
    await loadNodeStates(labId, generation)
    if (!current()) return
    savedAt.value = new Date()
    dirty.value = false
    loadedLabId.value = labId
    loadState.value = 'ready'
  } catch (exception) {
    if (!current()) return
    error.value = exception.status === 404 ? 'This lab does not exist.' : exception.message
    loadState.value = 'failed'
    if (exception.status === 404) {
      notify('error', error.value)
      void router.replace({ name: 'labs' })
    }
  } finally {
    if (current()) {
      await nextTick()
      if (current()) {
        restoreViewport()
        // Baseline after the canvas has rendered: any Vue Flow bookkeeping added
        // during the render is already present, but none of it is persisted.
        if (loadState.value === 'ready') markClean()
        suppressWatch = false
      }
    }
  }
}

function retryLoad() {
  if (loadState.value !== 'failed') return
  load()
}

function appendTemplate(template, position = null, image = '') {
  const id = String(nodes.value.reduce((max, node) => Math.max(max, Number(node.id) || 0), 0) + 1)
  if (template.kind === 'text' || template.kind === 'picture') {
    nodes.value.push({
      id,
      type: template.kind,
      position: position || { x: 140 + (nodes.value.length % 5) * 210, y: 120 + Math.floor(nodes.value.length / 5) * 130 },
      data: {
        id,
        name: template.kind === 'text' ? 'Text' : 'Picture',
        kind: template.kind,
        image: '',
        console: 'telnet',
        cpu: 1,
        ram: 64,
        uuid: '',
        platform: '',
        nvram: 0,
        delay: 0,
        sat: -1,
        extraXml: [],
        attributes: {},
        interfaces: []
      }
    })
    dirty.value = true
    return
  }
  const defaults = template.defaults || {}
  const ethernet = Math.max(0, defaults.ethernet ?? (template.kind === 'vpcs' ? 1 : 4))
  const interfaces = Array.from({ length: ethernet }, (_, index) => ({
    id: index,
    name: defaultPortName(template.kind, index),
    type: 'ethernet',
    network_id: '',
    attributes: {}
  }))
  const docker = template.kind === 'docker'
  const node = {
    id,
    type: 'lab',
    position: position || { x: 120 + (nodes.value.length % 5) * 210, y: 120 + Math.floor(nodes.value.length / 5) * 130 },
    data: {
      id,
      name: `${template.name || template.id}${id}`,
      kind: template.kind || 'qemu',
      template: template.id,
      icon: template.icon || '',
      image: image || '',
      iso: '',
      // Docker consoles are telnet only and there are no serial ports.
      console: docker ? 'telnet' : (defaults.console || 'telnet'),
      cpu: defaults.cpu || 1,
      ram: defaults.ram || 512,
      uuid: '',
      platform: '',
      nic: defaults.nic || '',
      serial: docker ? 0 : (defaults.serial || 0),
      config: '',
      interfaces
    }
  }
  nodes.value.push(node)
  dirty.value = true
}

function addTemplate(template, position = null) {
  if (!editorReady.value) return
  record()
  appendTemplate(template, position)
}

function addAnnotation(kind) {
  if (!editorReady.value) return
  if (kind === 'text') addTemplate({ id: '__text', name: 'Text', kind: 'text' }, viewportCenter())
  else if (kind === 'picture') addTemplate({ id: '__picture', name: 'Picture', kind: 'picture' }, viewportCenter())
}

function restoreFocusAfterClose(selector) {
  nextTick(() => {
    if (document.querySelector('.modal-backdrop, .context-menu, .editor-menu-panel, [role="dialog"][aria-modal="true"]')) return
    const target = document.querySelector(selector)
    if (target instanceof HTMLElement && target.isConnected) target.focus({ preventScroll: true })
  })
}

function closeTemplatePicker() {
  templatePickerOpen.value = false
  pickerPosition.value = null
  restoreFocusAfterClose('.ed-palette .add-node')
}

function openTemplatePicker(position = null) {
  if (!editorReady.value) return
  pickerPosition.value = position
  templatePickerOpen.value = true
}

function viewportCenter() {
  return screenToFlowCoordinate({ x: window.innerWidth / 2, y: window.innerHeight / 2 })
}

function addFromPicker({ template, count, image } = {}) {
  if (!editorReady.value) return
  // A canvas context menu supplies an explicit click position: keep its
  // original cascade. The top bar has no base, so allocate free grid slots
  // against the current graph (including earlier nodes in this batch).
  const explicitPosition = pickerPosition.value
  const base = explicitPosition || viewportCenter()
  const total = Math.max(1, Math.min(20, Math.trunc(Number(count) || 1)))
  const special = template.kind === 'text' || template.kind === 'picture'
  // The picker resolves the template's mapped image; text and picture nodes
  // have no image at all.
  const assignedImage = special ? '' : (image || '')
  let positions
  if (explicitPosition) {
    positions = Array.from({ length: total }, (_, index) => ({
      x: base.x + (index % 5) * 210,
      y: base.y + Math.floor(index / 5) * 130
    }))
  } else {
    try {
      positions = nextFreePositions(base, nodes.value, total, {
        width: special ? 200 : 96,
        height: special ? 72 : 86
      })
    } catch (exception) {
      notify('error', exception.message)
      templatePickerOpen.value = false
      pickerPosition.value = null
      return
    }
  }
  record()
  positions.forEach((position, index) => appendTemplate(template, position, assignedImage))
  templatePickerOpen.value = false
  pickerPosition.value = null
}

function openLinkDialog(source = '', target = '') {
  if (!editorReady.value) return
  linkDialog.value = { source, target }
}

function closeLinkDialog() {
  linkDialog.value = null
  restoreFocusAfterClose('.ed-palette .add-link')
}

function openNetworkPicker(position = null) {
  if (!editorReady.value) return
  networkPickerPosition.value = position
  networkPickerOpen.value = true
}

function closeNetworkPicker() {
  networkPickerOpen.value = false
  networkPickerPosition.value = null
  restoreFocusAfterClose('.ed-palette .add-network')
}

// Add one or more network objects at the click point or viewport centre.
function addNetworks({ name = '', count = 1, type = 'bridge', uplink = '' } = {}) {
  if (!editorReady.value) return
  if (type === 'host' && !canAdmin.value) {
    notify('error', HOST_ADMIN_CHANGE_MESSAGE)
    return
  }
  const requested = Math.max(1, Math.trunc(Number(count) || 1))
  // Every host network needs its own binding, so a host add is always one node.
  const total = type === 'host' ? 1 : requested
  const base = networkPickerPosition.value || viewportCenter()
  const baseName = String(name || '').trim()
  if (total > 0) record()
  for (let index = 0; index < total; index += 1) {
    const networkId = nextNetworkId()
    const networkName = baseName
      ? (total === 1 ? baseName : `${baseName}-${index + 1}`)
      : `Net-${networkId}`
    const network = networkNodeFromLab(
      { id: networkId, name: networkName, type, uplink: type === 'host' ? uplink : '' },
      networkNodes.value.length,
      nodes.value,
      nodes.value.map((node) => node.id)
    )
    network.position = {
      x: Math.round(base.x + (index % 5) * 220),
      y: Math.round(base.y + Math.floor(index / 5) * 130)
    }
    nodes.value.push(network)
  }
  closeNetworkPicker()
  rebuildEdges()
  dirty.value = true
}

function openAttachDialog({ networkId = '', nodeId = '' } = {}) {
  attachDialog.value = { networkId: String(networkId || ''), nodeId: String(nodeId || '') }
}

function closeAttachDialog() {
  attachDialog.value = null
  restoreFocusAfterClose('.inspector-attach-network, .ed-palette .add-network')
}

// Assign the chosen interface to exactly one network. Moving an interface that
// already belongs to another network overwrites its network_id, so the spoke
// and the previous network's badge are rebuilt from the new state.
function attachInterface({ networkId = '', nodeId = '', portIndex = 0 } = {}) {
  if (!editorReady.value) return
  const network = networkNodes.value.find((node) => String(node.data.id) === String(networkId))
  const device = linkNodes.value.find((node) => String(node.data.id) === String(nodeId))
  const iface = device?.data.interfaces?.[Number(portIndex)]
  if (!network || !iface) {
    notify('error', 'Choose a network, node and interface')
    return
  }
  record()
  iface.network_id = String(network.data.id)
  attachDialog.value = null
  rebuildEdges()
  dirty.value = true
}

// Create the link between the two chosen interfaces. When both interfaces are
// already attached to different links the target network is merged into the
// source network so no interface is silently dropped.
function createLink({ sourceId, sourceIndex, targetId, targetIndex }) {
  if (!editorReady.value) return
  const source = nodes.value.find((node) => node.id === sourceId)
  const target = nodes.value.find((node) => node.id === targetId)
  const sourcePort = source?.data.interfaces[sourceIndex]
  const targetPort = target?.data.interfaces[targetIndex]
  if (!source || !target || !sourcePort || !targetPort) {
    notify('error', 'Choose two nodes and interfaces')
    return
  }
  if (source.id === target.id) {
    notify('error', 'Pick two different nodes')
    return
  }
  const hasZeroNetwork = networkNodes.value.some((node) => String(node.data.id) === '0')
  const sourceNetwork = isAttachedNetworkId(sourcePort.network_id, hasZeroNetwork)
    ? String(sourcePort.network_id)
    : ''
  const targetNetwork = isAttachedNetworkId(targetPort.network_id, hasZeroNetwork)
    ? String(targetPort.network_id)
    : ''
  if (sourceNetwork && sourceNetwork === targetNetwork) {
    notify('error', 'Those interfaces are already linked')
    return
  }

  record()
  let networkId = sourceNetwork || targetNetwork
  if (sourceNetwork && targetNetwork) {
    const merged = networkNodes.value.find((node) => String(node.data.id) === targetNetwork)
    const kept = networkNodes.value.find((node) => String(node.data.id) === sourceNetwork)
    for (const node of nodes.value) {
      if (node.type === 'network') continue
      for (const iface of node.data.interfaces) {
        if (String(iface.network_id) === targetNetwork) iface.network_id = sourceNetwork
      }
    }
    nodes.value = nodes.value.filter(
      (node) => !(node.type === 'network' && String(node.data.id) === targetNetwork)
    )
    notify('info', `Merged ${merged?.data.name || 'link'} into ${kept?.data.name || 'link'}`)
  }
  if (!networkId) {
    networkId = nextNetworkId()
    const network = networkNodeFromLab(
      { id: networkId, name: `Net-${networkId}`, type: 'bridge' },
      networkNodes.value.length,
      nodes.value,
      nodes.value.map((node) => node.id)
    )
    network.position = {
      x: Math.round(((source.position.x || 0) + (target.position.x || 0)) / 2),
      y: Math.round(((source.position.y || 0) + (target.position.y || 0)) / 2)
    }
    nodes.value.push(network)
  }
  sourcePort.network_id = networkId
  targetPort.network_id = networkId
  rebuildEdges()
  dirty.value = true
  linkDialog.value = null
  restoreFocusAfterClose('.ed-palette .add-link')
}

// Only a device can start a drag-created link, and only another device or an
// existing network can receive it. Empty canvas, self-drops, text/picture
// nodes and the reverse direction stay invalid.
//
// Vue Flow also runs this validator over the existing edge list. A saved spoke
// is drawn network -> device when the device sits to the right of its network,
// and stored edges carry an id; keep the ones that are actually in the edge
// list valid so the validator can never hide a stored link. A connection that
// merely carries an id is not exempt: drag connections are narrowed below, so
// the rule fails closed.
function isValidLinkConnection(connection) {
  const source = nodes.value.find((node) => node.id === connection.source)
  const target = nodes.value.find((node) => node.id === connection.target)
  if (!source || !target || source.id === target.id) return false
  if (connection.id && edges.value.some((edge) => edge.id === connection.id)) return true

  return isDeviceNode(source)
    && (isDeviceNode(target) || target.type === 'network')
}

function connect(params) {
  if (!editorReady.value) return
  const source = nodes.value.find((node) => node.id === params.source)
  const target = nodes.value.find((node) => node.id === params.target)
  if (!source || !target || source.id === target.id) return

  if (isDeviceNode(source) && isDeviceNode(target)) {
    openLinkDialog(source.id, target.id)
    return
  }

  if (isDeviceNode(source) && target.type === 'network') {
    // Network graph ids are prefixed (__network-0); the dialog needs the
    // lab-format network id stored in data.id.
    openAttachDialog({
      networkId: target.data.id,
      nodeId: source.data.id
    })
  }
}

// Remove a network node without recording undo or detaching interfaces again.
// detachEdge() already owns both endpoint removals for a collapsed direct link.
function removeNetworkNode(networkId) {
  const before = nodes.value.length
  nodes.value = nodes.value.filter(
    (item) => !(item.type === 'network' && String(item.data.id) === String(networkId))
  )
  if (selected.value?.type === 'network' && String(selected.value.data.id) === String(networkId)) {
    selected.value = null
  }

  return nodes.value.length !== before
}

// A spoke edge owns exactly one interface. Deleting it detaches that interface
// only; the network object and its other spokes remain. A collapsed direct
// link owns both interfaces and the now-empty two-endpoint network: detach
// both, then remove the network node. If an endpoint cannot be resolved, keep
// the network and let the next rebuild decide whether it is visible.
function detachEdge(edge) {
  const meta = edge?.data || edgeMetadata.get(edge?.id)
  if (meta?.collapsed) {
    const source = nodes.value.find(
      (item) => item.type !== 'network' && String(item.data.id) === String(meta.sourceNodeId)
    )
    const target = nodes.value.find(
      (item) => item.type !== 'network' && String(item.data.id) === String(meta.targetNodeId)
    )
    const sourceIface = source?.data.interfaces?.[Number(meta.sourcePortIndex)]
    const targetIface = target?.data.interfaces?.[Number(meta.targetPortIndex)]
    let changed = false
    if (sourceIface) {
      sourceIface.network_id = ''
      changed = true
    }
    if (targetIface) {
      targetIface.network_id = ''
      changed = true
    }
    if (sourceIface && targetIface) {
      changed = removeNetworkNode(meta.networkId) || changed
    }

    return changed
  }
  const node = nodes.value.find(
    (item) => item.type !== 'network' && String(item.data.id) === String(meta?.nodeId)
  )
  const iface = node?.data.interfaces?.[Number(meta?.portIndex)]
  if (!iface) return false
  iface.network_id = ''

  return true
}

function removeEdge(edge) {
  if (!editorReady.value) return
  if (!edge) return
  record()
  if (detachEdge(edge)) {
    rebuildEdges()
    dirty.value = true
  }
}

function edgesChanged(changes) {
  if (!editorReady.value) return
  const removed = changes.filter((change) => change.type === 'remove' && edgeMetadata.has(change.id))
  if (!removed.length) return
  record()
  let changed = false
  for (const change of removed) {
    const edge = { id: change.id, data: edgeMetadata.get(change.id) }
    if (detachEdge(edge)) changed = true
  }
  if (changed) {
    rebuildEdges()
    dirty.value = true
  }
}

// Drop the interface references that no declared network can satisfy and keep
// every network object, including standalone ones. The helper replaces
// node/interface copies, which keeps Vue's reactivity intact.
function sanitizeLinks() {
  const sanitized = sanitizeTopologyLinks(nodes.value)
  nodes.value = sanitized.nodes
  // The Inspector holds a reference to the selected node object.
  const selectedId = selected.value?.id
  if (selectedId) selected.value = nodes.value.find((node) => node.id === selectedId) || null
  rebuildEdges()
}

function openInspector() {
  inspectorOpen.value = true
  rightTab.value = 'inspector'
}

function activateRightTab(tab) {
  if (tab === 'inspector') {
    inspectorOpen.value = true
    rightTab.value = 'inspector'
    return
  }
  assistantOpen.value = true
  rightTab.value = 'ai'
}

function focusRightTab(tab) {
  nextTick(() => {
    const element = document.getElementById(`right-tab-${tab}`)
    if (element instanceof HTMLElement && element.isConnected) element.focus({ preventScroll: true })
  })
}

function focusRightWorkspaceAfterClose() {
  nextTick(() => {
    if (rightWorkspaceOpen.value) {
      const active = rightTab.value === 'inspector' && inspectorOpen.value
        ? 'inspector'
        : (assistantOpen.value ? 'ai' : 'inspector')
      const element = document.getElementById(`right-tab-${active}`)
      if (element instanceof HTMLElement) element.focus({ preventScroll: true })
      return
    }
    const fallback = document.querySelector('[data-test="open-assistant"]')
      || document.querySelector('[data-test="view-menu"]')
    if (fallback instanceof HTMLElement) fallback.focus({ preventScroll: true })
  })
}

function onRightTabKeydown(event, current) {
  if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return
  event.preventDefault()
  event.stopPropagation()
  const order = ['inspector', 'ai']
  let target = current
  if (event.key === 'Home') target = order[0]
  else if (event.key === 'End') target = order[order.length - 1]
  else {
    const index = order.indexOf(current)
    const delta = event.key === 'ArrowRight' ? 1 : -1
    target = order[(index + delta + order.length) % order.length]
  }
  activateRightTab(target)
  focusRightTab(target)
}

function closeRightPanel() {
  if (rightTab.value === 'inspector') {
    inspectorOpen.value = false
    if (assistantOpen.value) rightTab.value = 'ai'
  } else {
    assistantOpen.value = false
    if (inspectorOpen.value) rightTab.value = 'inspector'
  }
  focusRightWorkspaceAfterClose()
}

function collapseInspector() {
  inspectorOpen.value = false
  if (assistantOpen.value) {
    rightTab.value = 'ai'
    focusRightWorkspaceAfterClose()
    return
  }
  nextTick(() => {
    const viewButton = document.querySelector('[data-test="view-menu"]')
    if (viewButton instanceof HTMLElement) viewButton.focus()
  })
}

function toggleAssistant() {
  if (isAssistantVisible.value) {
    closeAssistant()
    return
  }
  assistantOpen.value = true
  rightTab.value = 'ai'
}

function closeAssistant({ restoreFocus = false } = {}) {
  assistantOpen.value = false
  if (inspectorOpen.value) rightTab.value = 'inspector'
  if (restoreFocus) focusRightWorkspaceAfterClose()
}

function selectNode(event) {
  if (!editorReady.value) return
  selected.value = event.node
  openInspector()
}

function selectFromTable(node) {
  if (!editorReady.value) return
  selected.value = node
  openInspector()
}

function clearSelectionFromPane() {
  selected.value = null
  inspectorOpen.value = false
  if (assistantOpen.value) rightTab.value = 'ai'
}

function updateNode({ key, value }) {
  if (!editorReady.value) return
  if (!selected.value) return
  const previousKind = selected.value.data.kind
  selected.value.data[key] = value
  if (key === 'kind' && value !== previousKind) {
    // The Inspector resets its RAM draft when kind changes (new bounds apply).
    clearInvalidDraftFor(selected.value)
    if (value === 'docker') {
      // A container reference is not a store image, and docker is telnet only.
      selected.value.data.image = ''
      selected.value.data.iso = ''
      selected.value.data.console = 'telnet'
      selected.value.data.serial = 0
    } else if (previousKind === 'docker') {
      // Never let a container reference leak into a store-image field.
      selected.value.data.image = ''
    }
  }
  dirty.value = true
}

function applyTemplate(templateId) {
  if (!editorReady.value) return
  if (!selected.value || isAnnotationNode(selected.value)) return
  const template = templates.value.find((item) => item.id === templateId)
  if (!template) return
  record()
  const defaults = template.defaults || {}
  const invalidNode = selected.value
  const previousKind = invalidNode.data.kind
  const previousRam = invalidNode.data.ram
  selected.value.data.template = template.id
  selected.value.data.icon = template.icon || selected.value.data.icon
  if (template.kind) selected.value.data.kind = template.kind
  if (defaults.cpu) selected.value.data.cpu = defaults.cpu
  if (defaults.ram) selected.value.data.ram = defaults.ram
  if (defaults.console) selected.value.data.console = defaults.console
  if (defaults.nic) selected.value.data.nic = defaults.nic
  if (defaults.serial) selected.value.data.serial = defaults.serial
  if (Number.isInteger(defaults.ethernet)) updatePorts(defaults.ethernet)
  if (selected.value.data.kind === 'docker') {
    selected.value.data.image = template.options?.docker?.image || ''
    selected.value.data.console = 'telnet'
    selected.value.data.iso = ''
    selected.value.data.serial = 0
  } else if (previousKind === 'docker') {
    selected.value.data.image = ''
  }
  // A template that changes RAM or kind resets the Inspector draft, so the
  // node-scoped error must go with it. Other templates leave the draft live.
  if (String(selected.value.data.ram) !== String(previousRam) || selected.value.data.kind !== previousKind) {
    clearInvalidDraftFor(invalidNode)
  }
  // A template change can drop ports; never leave a dangling reference behind.
  sanitizeLinks()
  dirty.value = true
}

function updatePorts(count) {
  if (!editorReady.value) return
  if (!selected.value || selected.value.type === 'network' || isAnnotationNode(selected.value)) return
  record()
  const interfaces = selected.value.data.interfaces
  while (interfaces.length > count) interfaces.pop()
  while (interfaces.length < count) {
    interfaces.push({ id: interfaces.length, name: defaultPortName(selected.value.data.kind, interfaces.length), type: 'ethernet', network_id: '', attributes: {} })
  }
  // Shrinking drops interface references; the network objects stay.
  sanitizeLinks()
  dirty.value = true
}

function updateNetwork({ key, value }) {
  if (!editorReady.value) return
  const network = selectedNetwork.value
  if (!network) return
  if (key === 'name') {
    // Renaming an admin-provided host network is explicitly allowed.
    network.data.name = value
  } else if (key === 'type') {
    const previous = String(network.data.type || 'bridge')
    const next = String(value || 'bridge')
    if ((previous === 'host' || next === 'host') && !canAdmin.value) {
      notify('error', HOST_ADMIN_CHANGE_MESSAGE)
      return
    }
    if (next === 'host' && previous !== 'host' && !hostUplinks.value.length) {
      notify('error', 'No host uplinks are configured on the agent. An administrator must configure the allowlist first.')
      return
    }
    // Rewrite the icon only while it is still the previous type's default.
    if (network.data.icon === defaultNetworkIcon(previous)) {
      network.data.icon = defaultNetworkIcon(next)
    }
    network.data.type = next
    network.data.kind = next
    network.data.uplink = next === 'host'
      ? (previous === 'host' ? String(network.data.uplink || '') : hostUplinks.value[0])
      : ''
    network.data.attributes = {
      ...(network.data.attributes || {}),
      icon: network.data.icon,
      visibility: String(network.data.visibility ?? '0')
    }
    // The collapse rule follows the type and the current attachment count.
    rebuildEdges()
  } else if (key === 'uplink') {
    if (!isHostNetwork(network) || !canAdmin.value) {
      notify('error', HOST_ADMIN_CHANGE_MESSAGE)
      return
    }
    const next = String(value || '')
    if (!hostUplinks.value.includes(next)) {
      notify('error', `Host uplink "${next}" is not configured on the agent.`)
      return
    }
    network.data.uplink = next
  }
  dirty.value = true
}

// Convert an imported pnet/cloud/NAT/internal network to a real host binding.
// Only an administrator may introduce the binding; the usual type-change path
// deliberately refuses to guess an uplink.
function bindHostUplink({ uplink = '' } = {}) {
  if (!editorReady.value || !canAdmin.value) {
    notify('error', HOST_ADMIN_CHANGE_MESSAGE)
    return
  }
  const network = selectedNetwork.value
  if (!network || isHostNetwork(network)) return
  const next = String(uplink || '')
  if (!hostUplinks.value.includes(next)) {
    notify('error', `Host uplink "${next}" is not configured on the agent.`)
    return
  }
  record()
  const previous = String(network.data.type || 'bridge')
  if (network.data.icon === defaultNetworkIcon(previous)) network.data.icon = defaultNetworkIcon('host')
  network.data.type = 'host'
  network.data.kind = 'host'
  network.data.uplink = next
  network.data.attributes = {
    ...(network.data.attributes || {}),
    icon: network.data.icon,
    visibility: String(network.data.visibility ?? '0')
  }
  rebuildEdges()
  dirty.value = true
  notify('success', `Bound ${network.data.name} to host uplink ${next}`)
}

// Removing a network detaches every interface that used it. The interfaces
// stay on their devices and become unconnected; the network node disappears.
function deleteNetwork(node) {
  if (!editorReady.value) return
  if (!node || node.type !== 'network') return
  if (isHostNetwork(node) && !canAdmin.value) {
    notify('error', HOST_ADMIN_CHANGE_MESSAGE)
    return
  }
  record()
  const networkId = String(node.data.id)
  for (const item of nodes.value) {
    if (item.type === 'network') continue
    for (const iface of item.data.interfaces || []) {
      if (String(iface.network_id) === networkId) iface.network_id = ''
    }
  }
  nodes.value = nodes.value.filter((item) => item.id !== node.id)
  if (selected.value?.id === node.id) selected.value = null
  sanitizeLinks()
  dirty.value = true
}

function deleteNode(node) {
  if (!editorReady.value) return
  if (node?.type === 'network') {
    deleteNetwork(node)
    return
  }
  clearInvalidDraftFor(node)
  record()
  nodes.value = nodes.value.filter((item) => item.id !== node.id)
  if (selected.value?.id === node.id) selected.value = null
  sanitizeLinks()
  dirty.value = true
}

// Inspector and context-menu deletions are mouse-driven and were previously
// immediate. Confirm them in one place; keyboard/multi-delete keeps its
// existing undo-based workflow. Cancelling is a true no-op: nothing is
// recorded, selected, marked dirty or scheduled for save.
function confirmDeleteNode(node) {
  if (!editorReady.value) return
  if (!node || node.type === 'network') {
    deleteNode(node)
    return
  }
  const name = node.data?.name || node.id
  const message = `Delete “${name}”? Its interfaces will be detached, declared networks will remain, and any runtime state for this node will be stopped and wiped when the deletion is saved.`
  if (!window.confirm(message)) return
  deleteNode(node)
}

function downloadConfig(node) {
  if (!node || isAnnotationNode(node)) return
  const blob = new Blob([node.data.config || ''], { type: 'text/plain' })
  const url = URL.createObjectURL(blob)
  const anchor = document.createElement('a')
  anchor.href = url
  anchor.download = `${node.data.name || node.id}.cfg`
  anchor.click()
  URL.revokeObjectURL(url)
}

async function openSnapshots() {
  if (!editorReady.value) return
  showSnapshots.value = true
  await loadSnapshots()
}

function closeSnapshots() {
  showSnapshots.value = false
  restoreFocusAfterClose('[data-test="lab-menu"]')
}

function openLabInfo() {
  labInfoOpen.value = true
  nextTick(() => {
    const dialog = document.querySelector('[data-test="lab-info-dialog"]')
    if (dialog instanceof HTMLElement) dialog.focus({ preventScroll: true })
  })
}

function closeLabInfo() {
  labInfoOpen.value = false
  restoreFocusAfterClose('[data-test="lab-menu"]')
}

async function loadSnapshots() {
  const generation = loadGeneration
  const labId = loadedLabId.value
  if (!editorReady.value || !labId) return
  const current = () => generation === loadGeneration && props.id === labId && loadedLabId.value === labId
  try {
    const response = await api.snapshots(labId)
    if (!current()) return
    snapshots.value = response.data
  } catch (exception) {
    if (!current()) return
    notify('error', exception.message)
  }
}

async function createSnapshot() {
  if (!editorReady.value) return
  const generation = loadGeneration
  const labId = loadedLabId.value
  const current = () => generation === loadGeneration && props.id === labId && loadedLabId.value === labId
  try {
    await api.createSnapshot(labId, snapshotName.value)
    if (!current()) return
    snapshotName.value = ''
    notify('success', 'Snapshot created')
    await loadSnapshots()
  } catch (exception) {
    if (!current()) return
    notify('error', exception.message)
  }
}

async function restoreSnapshot(snapshot) {
  if (!editorReady.value) return
  if (hostActionRestricted.value) {
    notify('error', 'Restoring a snapshot of a lab with a host network requires an administrator.')
    return
  }
  if (!window.confirm(`Restore snapshot “${snapshot.name}”?`)) return
  const generation = loadGeneration
  const labId = loadedLabId.value
  const current = () => generation === loadGeneration && props.id === labId && loadedLabId.value === labId
  try {
    if (!(await save({ silent: true }))) return
    if (!current()) return
    await api.restoreSnapshot(labId, snapshot.id)
    if (!current()) return
    showSnapshots.value = false
    await load()
    if (props.id === labId && loadedLabId.value === labId && loadState.value === 'ready') {
      notify('success', 'Snapshot restored')
    }
  } catch (exception) {
    if (!current()) return
    notify('error', exception.message)
  }
}

async function deleteSnapshot(snapshot) {
  if (!editorReady.value) return
  const generation = loadGeneration
  const labId = loadedLabId.value
  const current = () => generation === loadGeneration && props.id === labId && loadedLabId.value === labId
  try {
    await api.deleteSnapshot(labId, snapshot.id)
    if (!current()) return
    await loadSnapshots()
  } catch (exception) {
    if (!current()) return
    notify('error', exception.message)
  }
}

async function runBulk(action = bulkAction.value) {
  if (!editorReady.value) return
  const generation = loadGeneration
  const labId = loadedLabId.value
  const current = () => generation === loadGeneration && props.id === labId && loadedLabId.value === labId
  const candidates = (getSelectedNodes.value.length ? getSelectedNodes.value : (selected.value ? [selected.value] : []))
    .filter((node) => isDeviceNode(node))
  if (!candidates.length) return
  const nodesToRun = candidates.filter((node) => nodeControls(nodeStates.value[String(node.data.id)])[action])
  if (!nodesToRun.length) {
    notify('info', 'No matching nodes to ' + action)
    return
  }
  try {
    for (const node of nodesToRun) {
      if (!current()) return
      try {
        if (action === 'start') await api.labNodeStart(labId, node.data.id)
        if (action === 'stop') await api.labNodeStop(labId, node.data.id)
        if (action === 'wipe') await api.labNodeWipe(labId, node.data.id)
        if (!current()) return
      } catch (exception) {
        if (!current()) return
        notify('error', `${node.data.name}: ${exception.message}`)
        return
      }
    }
    if (current()) notify('success', `${action} requested for ${nodesToRun.length} node(s)`)
  } finally {
    if (current()) await loadNodeStates(labId, generation)
  }
}

// Every wipe scope is confirmed before any save or runtime request. Cancel is
// a complete no-op: no save, no stop, no wipe and no state refresh.
const WIPE_CONSEQUENCE = 'Running nodes are stopped and their runtime state and disks are cleared; saved topology and configuration remain.'

function confirmLabWipe() {
  if (!editorReady.value) return
  if (!window.confirm(`Wipe lab “${labName.value}”? ${WIPE_CONSEQUENCE}`)) return
  void run('wipe')
}

async function confirmNodeWipe(node) {
  if (!editorReady.value || !isDeviceNode(node)) return
  const name = node?.data?.name || node?.id || 'node'
  if (!window.confirm(`Wipe node “${name}”? ${WIPE_CONSEQUENCE}`)) return
  await nodeControl('wipe', node)
}

async function confirmBulkWipe() {
  if (!editorReady.value) return
  const candidates = (getSelectedNodes.value.length ? getSelectedNodes.value : (selected.value ? [selected.value] : []))
    .filter((node) => isDeviceNode(node))
  const nodesToRun = candidates.filter((node) => nodeControls(nodeStates.value[String(node.data.id)]).wipe).length
  if (!nodesToRun) {
    notify('info', 'No matching nodes to wipe')
    return
  }
  const count = nodesToRun === 1 ? '1 selected node' : `${nodesToRun} selected nodes`
  if (!window.confirm(`Wipe ${count}? ${WIPE_CONSEQUENCE}`)) return
  await runBulk('wipe')
}

function menuPosition(event) {
  const viewportWidth = window.innerWidth || 1024
  const viewportHeight = window.innerHeight || 768
  const width = Math.min(260, viewportWidth - 16)
  const height = Math.min(420, viewportHeight - 16)
  const x = Number.isFinite(event?.clientX) ? event.clientX : 16
  const y = Number.isFinite(event?.clientY) ? event.clientY : 16
  return {
    x: Math.max(8, Math.min(x, viewportWidth - width - 8)),
    y: Math.max(8, Math.min(y, viewportHeight - height - 8))
  }
}

function rememberContextTrigger(event) {
  const target = event?.target
  if (target instanceof HTMLElement && target.isConnected) contextMenuReturnFocus = target
  else if (document.activeElement instanceof HTMLElement && document.activeElement !== document.body) {
    contextMenuReturnFocus = document.activeElement
  } else contextMenuReturnFocus = null
}

function showContextMenu(event, items) {
  rememberContextTrigger(event)
  contextMenuSeq += 1
  contextMenu.value = { id: contextMenuSeq, ...menuPosition(event), items }
}

function openPaneMenu(payload) {
  if (!editorReady.value) return
  const event = payload?.event || payload
  event?.preventDefault?.()
  const flowPosition = screenToFlowCoordinate({ x: event.clientX, y: event.clientY })
  const items = [
    { label: 'Add node', icon: 'node', action: () => openTemplatePicker(flowPosition) },
    { label: 'Add link', icon: 'link', action: () => openLinkDialog() },
    { label: 'Add network', icon: 'network', action: () => openNetworkPicker(flowPosition) },
    { label: 'Add text', icon: 'text', action: () => addTemplate({ id: '__text', name: 'Text', kind: 'text' }, flowPosition) },
    { label: 'Add picture', icon: 'image', action: () => addTemplate({ id: '__picture', name: 'Picture', kind: 'picture' }, flowPosition) },
    { separator: true },
    { label: 'Paste', icon: 'duplicate', disabled: !clipboard.value?.length, action: pasteSelection },
    { label: 'Fit view', icon: 'fit', action: fit },
    { label: 'Presentation mode', icon: 'presentation', action: () => { presentation.value = true } }
  ]
  showContextMenu(event, items)
}

async function nodeControl(action, node) {
  if (!editorReady.value || !isDeviceNode(node)) return
  const generation = loadGeneration
  const labId = loadedLabId.value
  const current = () => generation === loadGeneration && props.id === labId && loadedLabId.value === labId
  try {
    if (action === 'start') await api.labNodeStart(labId, node.data.id)
    if (action === 'stop') await api.labNodeStop(labId, node.data.id)
    if (action === 'wipe') await api.labNodeWipe(labId, node.data.id)
    if (!current()) return
    notify('success', `${action} requested for ${node.data.name}`)
  } catch (exception) {
    if (!current()) return
    if (/already running/i.test(exception.message || '')) {
      notify('error', `${node.data.name} is already running`)
    } else {
      notify('error', exception.message)
    }
  } finally {
    if (current()) await loadNodeStates(labId, generation)
  }
}

function duplicateNode(node) {
  if (!editorReady.value || hostActionRestricted.value) return
  if (node?.type === 'network') return
  record()
  const next = nodes.value.reduce((max, item) => Math.max(max, Number(item.id) || 0), 0) + 1
  const copy = JSON.parse(JSON.stringify(node))
  copy.id = String(next)
  copy.data.id = String(next)
  copy.data.name = `${node.data.name}-copy`
  copy.data.interfaces = copy.data.interfaces.map((iface) => ({ ...iface, network_id: '' }))
  copy.position = { x: node.position.x + 32, y: node.position.y + 32 }
  nodes.value.push(copy)
  dirty.value = true
}

function openNodeMenu(payload) {
  if (!editorReady.value) return
  const event = payload?.event || payload
  const node = payload?.node || selected.value
  if (!event || !node) return
  event.preventDefault?.()
  selected.value = node
  openInspector()
  if (node.type === 'network') {
    const items = [
      {
        label: 'Attach node…',
        icon: 'attach',
        disabled: linkNodes.value.length === 0,
        action: () => openAttachDialog({ networkId: node.data.id })
      },
      { label: 'Edit network', icon: 'edit', action: () => { selected.value = node; openInspector() } },
      { separator: true },
      (!isHostNetwork(node) || canAdmin.value)
        ? { label: 'Delete network', icon: 'trash', danger: true, action: () => deleteNetwork(node) }
        : {
            label: 'Delete network (admin only)',
            icon: 'trash',
            danger: true,
            disabled: true,
            title: 'Only an administrator can delete a host network.'
          }
    ]
    showContextMenu(event, items)
    return
  }
  const engine = isDeviceNode(node)
  const items = []
  if (engine) {
    const controls = nodeControls(nodeStates.value[String(node.data.id)])
    items.push({ label: 'Open console', icon: 'terminal', action: () => openNodeConsole(node) })
    if (controls.start) items.push({ label: 'Start node', icon: 'play', action: () => nodeControl('start', node) })
    if (controls.stop) items.push({ label: 'Stop node', icon: 'stop', action: () => nodeControl('stop', node) })
    if (controls.wipe) {
      items.push({ separator: true })
      items.push({ label: 'Wipe node', icon: 'trash', danger: true, action: () => confirmNodeWipe(node) })
    }
    if (nodeStates.value[String(node.data.id)] === 'running') {
      const hasZeroNetwork = networkNodes.value.some((network) => String(network.data.id) === '0')
      const children = (node.data.interfaces || []).map((iface, index) => {
        const connected = isAttachedNetworkId(iface.network_id, hasZeroNetwork)
        return {
          label: portLabel(node, index),
          hint: connected ? '' : 'not connected',
          disabled: !connected,
          action: () => openCaptureDialog(node, index)
        }
      })
      if (children.length) items.push({ label: 'Capture', icon: 'capture', children })
    }
    items.push({ label: 'Add link…', icon: 'link', action: () => openLinkDialog(node.id), disabled: linkNodes.value.length < 2 })
    items.push({
      label: 'Attach to network…',
      icon: 'attach',
      action: () => openAttachDialog({ nodeId: node.id }),
      disabled: networkNodes.value.length === 0 || !(node.data.interfaces || []).length
    })
    items.push({ separator: true })
  }
  items.push({ label: 'Configure', icon: 'edit', action: () => { selected.value = node; openInspector() } })
  items.push({
    label: 'Duplicate',
    icon: 'duplicate',
    disabled: hostActionRestricted.value,
    title: hostActionRestricted.value
      ? 'Duplicating a lab with a host network requires an administrator.'
      : 'Duplicate this node',
    action: () => duplicateNode(node)
  })
  items.push({ separator: true })
  items.push({ label: 'Delete', icon: 'trash', danger: true, action: () => confirmDeleteNode(node) })
  showContextMenu(event, items)
}

function openEdgeMenu(payload) {
  if (!editorReady.value) return
  const event = payload?.event || payload
  const edge = payload?.edge
  if (!event || !edge) return
  event.preventDefault?.()
  const networkId = edge?.data?.networkId || edgeMetadata.get(edge?.id)?.networkId
  const items = [
    { label: 'Rename network', icon: 'edit', action: () => {
      const network = networkNodes.value.find((item) => String(item.data.id) === String(networkId))
      if (!network) return
      const name = window.prompt('Network name', network.data.name)
      if (name === null || !name.trim()) return
      network.data.name = name.trim()
      rebuildEdges()
      dirty.value = true
    } },
    { separator: true },
    { label: 'Delete link', icon: 'trash', danger: true, action: () => removeEdge(edge) }
  ]
  showContextMenu(event, items)
}

function closeContextMenu(detail = {}) {
  const hadMenu = Boolean(contextMenu.value)
  contextMenu.value = null
  if (!hadMenu) return
  const target = contextMenuReturnFocus
  contextMenuReturnFocus = null
  if (!detail?.restoreFocus || !target || !target.isConnected) return
  nextTick(() => {
    if (document.querySelector('.modal-backdrop, .context-menu, [role="dialog"][aria-modal="true"]')) return
    if (!target.isConnected) return
    target.focus?.({ preventScroll: true })
  })
}

async function openNodeConsole(node) {
  if (!editorReady.value || !isDeviceNode(node)) return
  try {
    await openConsole(props.id, { id: node.data.id, name: node.data.name })
  } catch (exception) {
    notify('error', exception.message)
  }
}

function openCaptureDialog(node, index) {
  if (!editorReady.value || !isDeviceNode(node)) return
  // The canonical stored interface position and its display label travel
  // together; the API never receives an ifname, tap or encoded IOL id.
  captureDialog.value = { node, index, label: portLabel(node, index) }
}

function closeCaptureDialog() {
  captureDialog.value = null
  restoreFocusAfterClose('.inspector .capture-port, .ed-palette .add-node')
}

async function startCaptureFromDialog(options) {
  if (!editorReady.value) return
  const dialog = captureDialog.value
  if (!dialog) return
  const { node, index, label } = dialog
  try {
    await startCapture({
      labId: props.id,
      nodeId: String(node.data.id),
      labName: labName.value,
      nodeName: node.data.name,
      index,
      label,
      options
    })
    captureDialog.value = null
    restoreFocusAfterClose('.inspector .capture-port, .ed-palette .add-node')
  } catch (exception) {
    notify('error', exception.message)
  }
}

function payload() {
  return toPayload(labName.value, revision.value, nodes.value)
}

// An invalid RAM draft is never sent. Keep it dirty and quiet rather than
// autosaving a value the user did not accept.
function onRamInvalid(message) {
  if (!editorReady.value) return
  error.value = message
  markRamInvalid(message)
}

function onRamValid() {
  if (!editorReady.value) return
  clearRamDraft()
}

async function save({ silent = false } = {}) {
  if (!editorReady.value) return false
  // Fail closed while a committed RAM draft is invalid: the previous valid
  // value must never be persisted behind the user's back by Ctrl+S, Start or
  // another explicit save. No request is sent and nothing is reported as saved.
  if (ramInvalid.value) {
    error.value = ramError.value || 'Fix the invalid RAM value before saving.'
    notify('error', error.value)
    dirty.value = true
    window.clearTimeout(autosaveTimer)
    return false
  }
  if (saving.value) return false
  const generation = loadGeneration
  const labId = loadedLabId.value
  const current = () => generation === loadGeneration && props.id === labId && loadedLabId.value === labId
  saving.value = true
  error.value = ''
  let sentCanonical = ''
  let saved = false
  try {
    // The baseline must match the bytes sent, not the state when the response
    // arrives. An edit made during the request stays dirty and schedules next.
    sentCanonical = canonicalState()
    const data = (await api.saveLab(labId, payload())).data
    if (!current()) return false
    revision.value = data.revision
    savedAt.value = new Date()
    clearRamDraft({ reschedule: false })
    autosavePaused.value = false
    if (!silent) notify('success', 'Lab saved')
    saved = true
    return true
  } catch (exception) {
    if (!current()) return false
    if (exception.status === 409) {
      // No baseline update: the conflict flow keeps the editor dirty and the
      // conflict modal visible until the user reloads or overwrites.
      autosavePaused.value = true
      conflict.value = { revision: exception.details?.revision ?? '?' }
      conflictOpen.value = true
      return false
    } else {
      error.value = exception.message
      notify('error', exception.message)
      // A server rejection of RAM keeps the invalid draft visible and prevents
      // another autosave retry from claiming the old value was saved. The API
      // envelope puts the field in top-level `details`, so prefer that over
      // matching the translated message alone.
      if (exception.status === 422
        && (exception.details?.field === 'ram' || /ram/i.test(exception.message))) {
        markRamInvalid(exception.message)
      }
      throw exception
    }
  } finally {
    if (generation === loadGeneration) {
      saving.value = false
      if (saved) commitSaved(sentCanonical)
    }
  }
}

async function saveAndRefreshAssistant() {
  if (!editorReady.value || assistantSaving.value) return
  assistantSaving.value = true
  try {
    const saved = await save({ silent: true })
    if (saved) notify('success', `Assistant context refreshed at revision ${revision.value}`)
  } catch {
    // save() already surfaced the conflict or request error.
  } finally {
    assistantSaving.value = false
  }
}

function openFaultPracticeLab(labId) {
  if (!labId) return
  faultDialogOpen.value = false
  router.push({ name: 'editor', params: { id: String(labId) } })
}

async function reload() {
  if (!editorReady.value) return
  conflict.value = null
  conflictOpen.value = false
  autosavePaused.value = false
  // load() re-baselines from the canonical server payload in its finally block.
  await load()
}

function openProjectReplace({ projectRevision } = {}) {
  if (!editorReady.value) return
  projectReplaceRevision.value = Number(projectRevision || 0)
  projectWorkspaceOpen.value = false
  projectReplaceOpen.value = true
}

async function onProjectReplaced() {
  if (!editorReady.value) return
  projectReplaceOpen.value = false
  projectWorkspaceRefresh.value += 1
  projectWorkspaceOpen.value = true
}

async function onProjectWorkspaceApplied() {
  if (!editorReady.value) return
  projectWorkspaceOpen.value = false
  await onYamlApplied()
}

// Apply bumps the revision on the server. Reuse the reload path instead of
// saving over the rebuild, and clear any conflict so the editor cannot loop.
async function onYamlApplied() {
  if (!editorReady.value) return
  yamlPanelOpen.value = false
  conflict.value = null
  conflictOpen.value = false
  autosavePaused.value = false
  dirty.value = false
  window.clearTimeout(autosaveTimer)
  await load()
}

// Cancel only dismisses the dialog. The remote revision and the autosave pause
// survive, and the persistent banner offers a way back until Reload or a
// successful Overwrite resolves the conflict.
function cancelConflict() {
  conflictOpen.value = false
  autosavePaused.value = true
  restoreFocusAfterClose('[data-test="resolve-conflict"]')
}

function openConflict() {
  if (!conflict.value) return
  conflictOpen.value = true
}

async function overwrite() {
  if (!editorReady.value) return
  const generation = loadGeneration
  const labId = loadedLabId.value
  const current = () => generation === loadGeneration && props.id === labId && loadedLabId.value === labId
  try {
    const remote = (await api.lab(labId)).data
    if (!current()) return
    revision.value = remote.revision
    if (!(await save())) return
    if (!current()) return
    // save() clears the pause and re-baselines dirty from the bytes it sent.
    conflict.value = null
    conflictOpen.value = false
  } catch (exception) {
    if (!current()) return
    error.value = exception.message
  }
}

async function run(action) {
  if (!editorReady.value) return
  const generation = loadGeneration
  const labId = loadedLabId.value
  const current = () => generation === loadGeneration && props.id === labId && loadedLabId.value === labId
  try {
    if (!(await save({ silent: true }))) return
    if (!current()) return
    const result = await api[`${action}Lab`](labId)
    if (!current()) return
    if (result.job_id) {
      const id = notify('info', `${action} started`, 0)
      const poll = window.setInterval(async () => {
        if (!current()) {
          window.clearInterval(poll)
          jobPollTimers.delete(poll)
          return
        }
        try {
          const job = (await api.job(result.job_id)).data
          if (!current()) {
            window.clearInterval(poll)
            jobPollTimers.delete(poll)
            return
          }
          progress(id, job.progress)
          if (job.state !== 'running' && job.state !== 'queued') {
            window.clearInterval(poll)
            jobPollTimers.delete(poll)
            dismiss(id)
            notify(job.state === 'succeeded' ? 'success' : 'error', `${action} ${job.state}`)
            loadNodeStates(labId, generation)
          }
        } catch {
          window.clearInterval(poll)
          jobPollTimers.delete(poll)
          if (current()) dismiss(id)
        }
      }, 500)
      jobPollTimers.add(poll)
    } else {
      notify('success', `${action} requested`)
      loadNodeStates(labId, generation)
    }
  } catch (exception) {
    if (!current()) return
    // A broken host binding fails before any node starts. Name the remediation
    // so an editor knows an administrator must fix the binding, not the device.
    const message = /uplink|host network/i.test(exception.message || '')
      ? `${exception.message} An administrator must re-bind or remove the host network before starting.`
      : exception.message
    notify('error', message)
  }
}

function fit() {
  fitView({ padding: 0.15 })
}

function duplicateSelected() {
  if (hostActionRestricted.value) {
    notify('error', 'Duplicating a lab with a host network requires an administrator.')
    return
  }
  const selectedNodes = (getSelectedNodes.value.length ? getSelectedNodes.value : (selected.value ? [selected.value] : []))
    .filter((node) => node.type !== 'network')
  if (!selectedNodes.length) return
  record()
  let next = nodes.value.reduce((max, node) => Math.max(max, Number(node.id) || 0), 0)
  const copies = selectedNodes.map((node) => {
    next += 1
    const copy = JSON.parse(JSON.stringify(node))
    copy.id = String(next)
    copy.data.id = String(next)
    copy.data.name = `${node.data.name}-copy`
    copy.data.interfaces = copy.data.interfaces.map((iface) => ({ ...iface, network_id: '' }))
    copy.position = { x: node.position.x + 40, y: node.position.y + 40 }
    return copy
  })
  nodes.value.push(...copies)
  dirty.value = true
}

function copySelection() {
  if (!editorReady.value) return
  const selectedNodes = (getSelectedNodes.value.length ? getSelectedNodes.value : (selected.value ? [selected.value] : []))
    .filter((node) => node.type !== 'network')
  if (!selectedNodes.length) return
  clipboard.value = JSON.parse(JSON.stringify(selectedNodes))
  notify('info', `Copied ${selectedNodes.length} node(s)`)
}

function pasteSelection() {
  if (!editorReady.value) return
  const pasted = (clipboard.value || []).filter((node) => node.type !== 'network')
  if (!pasted.length) return
  record()
  let next = nodes.value.reduce((max, node) => Math.max(max, Number(node.id) || 0), 0)
  for (const node of pasted) {
    next += 1
    const copy = JSON.parse(JSON.stringify(node))
    copy.id = String(next)
    copy.data.id = String(next)
    copy.data.name = `${node.data.name}-paste`
    copy.data.interfaces = copy.data.interfaces.map((iface) => ({ ...iface, network_id: '' }))
    copy.position = { x: node.position.x + 60, y: node.position.y + 60 }
    nodes.value.push(copy)
  }
  dirty.value = true
}

function saveViewport() {
  try {
    localStorage.setItem(`teralab.view.${session.user?.id || 'anon'}.${props.id}`, JSON.stringify(getViewport()))
  } catch {}
}

function restoreViewport() {
  try {
    const raw = localStorage.getItem(`teralab.view.${session.user?.id || 'anon'}.${props.id}`)
    if (raw) setViewport(JSON.parse(raw), { duration: 0 })
  } catch {}
}

function keydown(event) {
  if (!editorReady.value) return
  if (event.key === 'Escape' && presentation.value) {
    presentation.value = false
    return
  }
  if (event.key === 'Escape' && faultDialogOpen.value) return
  if (event.key === 'Escape' && showSnapshots.value) {
    closeSnapshots()
    return
  }
  if (event.key === 'Escape' && conflictOpen.value) {
    cancelConflict()
    return
  }
  if (event.key === 'Escape' && labInfoOpen.value) {
    closeLabInfo()
    return
  }
  if (event.key === 'Escape' && assistantSettingsOpen.value) {
    assistantSettingsOpen.value = false
    return
  }
  if (event.key === 'Escape' && contextMenu.value) {
    closeContextMenu({ restoreFocus: true })
    return
  }
  if (event.key === 'Escape' && isAssistantVisible.value) {
    closeAssistant({ restoreFocus: true })
    return
  }
  const target = event.target
  if (target instanceof HTMLElement) {
    // Menu and panel keystrokes belong to those controls; they must never fall
    // through to canvas shortcuts (Delete/Backspace/arrows/undo/paste).
    if (target.closest('.editor-menu-panel, .context-menu, [role="menu"], .modal-backdrop, [role="dialog"][aria-modal="true"], .template-picker')) return
    if (['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName) || target.isContentEditable) return
    const chromeTarget = target.closest('.right-workspace, .ed-topbar, .ed-palette, .ed-status')
    const shortcutKey = (event.ctrlKey || event.metaKey)
      && ['s', 'z', 'y', 'c', 'v'].includes(event.key.toLowerCase())
    if (chromeTarget && !shortcutKey) return
  }
  if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
    event.preventDefault()
    // save() surfaces its own error; this fire-and-forget caller must not create
    // an unhandled rejection when a 401 redirects to login.
    save().catch(() => {})
  } else if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'z') {
    event.preventDefault()
    event.shiftKey ? redo() : undo()
  } else if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'y') {
    event.preventDefault()
    redo()
  } else if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'c') {
    event.preventDefault()
    copySelection()
  } else if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'v') {
    event.preventDefault()
    pasteSelection()
  } else if ((event.key === 'Delete' || event.key === 'Backspace') && selected.value) {
    event.preventDefault()
    deleteNode(selected.value)
  } else if (['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight'].includes(event.key) && selected.value) {
    event.preventDefault()
    const delta = event.shiftKey ? 20 : 5
    if (event.key === 'ArrowUp') selected.value.position.y -= delta
    if (event.key === 'ArrowDown') selected.value.position.y += delta
    if (event.key === 'ArrowLeft') selected.value.position.x -= delta
    if (event.key === 'ArrowRight') selected.value.position.x += delta
    dirty.value = true
  }
}

// Any selection change discards the previous node's RAM draft (including the
// pane-click path that sets selected to null directly in the template).
watch(
  () => selected.value?.id,
  (id, previous) => {
    if (previous !== undefined && String(id ?? '') !== String(previous ?? '') && ramInvalidNodeId.value !== '') {
      clearRamDraft()
    }
  }
)

// Safety net for every other path that replaces the draft owner's RAM/kind
// (template defaults, graph restore, reload, YAML apply). Image-only and port
// edits do not reset the Inspector draft, so they keep the block live.
watch(
  () => {
    if (ramInvalidNodeId.value === '') return null
    const node = nodes.value.find((item) => String(item.id) === ramInvalidNodeId.value)
    return node ? `${String(node.data?.ram)}|${String(node.data?.kind)}` : 'missing'
  },
  (current, previous) => {
    if (previous !== null && current !== previous) clearRamDraft()
  }
)

watch(
  [nodes, labName],
  () => {
    if (suppressWatch) return
    // An invalid RAM draft is held in the Inspector, not in the canonical
    // payload. Keep it dirty until clearRamDraft() restores the prior state.
    if (ramInvalidNodeId.value !== '') return
    const changed = canonicalState() !== cleanBaseline
    dirty.value = changed
    if (changed) scheduleAutosave()
  },
  { deep: true }
)

// A draft dismissed from the conflict dialog is still dirty, so the native
// tab-close guard follows `dirty` rather than dialog visibility. It never
// replays a mutation; it only asks the browser to confirm the loss.
function beforeUnload(event) {
  if (!dirty.value) return
  event.preventDefault()
  event.returnValue = ''
}

function syncUnloadGuard() {
  if (dirty.value) window.addEventListener('beforeunload', beforeUnload)
  else window.removeEventListener('beforeunload', beforeUnload)
}

watch(dirty, syncUnloadGuard)

watch(() => props.id, (next, previous) => {
  if (!next || next === previous) return
  faultDialogOpen.value = false
  assistantSettingsOpen.value = false
  assistantOpen.value = false
  // Same-record navigation has already passed onBeforeRouteUpdate's dirty
  // guard; load always targets the new route id with a fresh generation.
  void load()
})

onMounted(() => {
  load()
  loadTemplateAllowlist()
  window.addEventListener('keydown', keydown)
  window.addEventListener('click', closeContextMenu)
  window.addEventListener('blur', closeContextMenu)
})

// A session expiry redirect, an intentional route change and a same-record A→B
// lab switch all discard an in-memory draft. Share one confirm so Cancel keeps
// the route, lab id and draft in place for both navigation shapes.
function confirmDiscardDraft() {
  if (!dirty.value) return true
  return window.confirm(
    'This lab has unsaved changes. Your session may have expired; signing in again will not restore the draft. Cancel to keep editing in this tab.'
  )
}

onBeforeRouteLeave(() => confirmDiscardDraft())
onBeforeRouteUpdate((to, from) => {
  if (String(to.params.id ?? '') === String(from.params.id ?? '')) return true
  return confirmDiscardDraft()
})
onBeforeUnmount(() => {
  loadGeneration += 1
  window.removeEventListener('keydown', keydown)
  window.removeEventListener('click', closeContextMenu)
  window.removeEventListener('blur', closeContextMenu)
  window.removeEventListener('beforeunload', beforeUnload)
  window.clearTimeout(autosaveTimer)
  autosaveTimer = null
  clearJobPollTimers()
})
</script>

<style scoped>
.editor-loading,
.editor-failed {
  display: grid;
  place-content: center;
  gap: 12px;
  min-height: 60vh;
  padding: 24px;
  text-align: center;
}

.editor-failed-actions {
  display: flex;
  justify-content: center;
  align-items: center;
  gap: 16px;
}

.editor-failed .error {
  color: var(--err, #ff5d7a);
}

.conflict-banner {
  position: absolute; z-index: 13; top: 64px; right: 12px;
  display: flex; align-items: center; gap: 10px;
  padding: 6px 10px; border: 1px solid var(--amber, #ffb454); border-radius: 6px;
  background: rgba(24, 16, 4, 0.92); color: var(--amber, #ffb454);
  font: 500 11px/1.3 var(--mono);
}
.conflict-banner button { font-size: 10px; }
.bulk-wipe { color: var(--err, #ff5d7a); }
.host-action-hint { color: var(--amber, #ffb454); font: 500 11px/1.3 var(--mono); }
</style>
