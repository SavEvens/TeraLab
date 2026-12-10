# TeraLab

**Build, run, and troubleshoot network labs on infrastructure you control.**

TeraLab is a self-hosted, open-source network lab platform for engineers, educators, and operations teams. Build virtual network topologies in your browser using virtual machines, containers, router images, and lightweight endpoints—all from one editor.

Connect devices, start labs, open consoles, and inspect live network traffic without leaving your browser. Prefer automation? Create and manage labs using YAML or import existing EVE-NG-compatible `.unl` projects.

Your labs, images, and data stay on your own server. TeraLab has no telemetry or phone-home service.

## Features

### Build flexible network topologies

Run different types of devices together in a single lab:

| Engine | Supported devices |
| --- | --- |
| **QEMU** | Virtual machines and network appliances |
| **Docker** | Containers and network tools |
| **Cisco IOL** | IOS on Linux routers and switches |
| **Dynamips** | Classic Cisco IOS appliances |
| **VPCS** | Lightweight PC endpoints |
| **FRRouting** | Preconfigured FRR routing environments |

TeraLab provides the orchestration. You supply any proprietary images and the licenses required to use them.

### Visual topology editor

Design and manage labs using an interactive browser-based canvas.

- Add devices, networks, text, and images.
- Connect devices with drag-to-link workflows.
- Configure devices and interfaces through the Inspector.
- Use undo/redo, zoom, minimap, and autosave.
- Save snapshots and reopen resizable device consoles.
- Work with Linux bridges and Open vSwitch networks.

### Labs as code

Build labs visually or define them in YAML for repeatable deployments and automation.

- Import and export portable `.unl` projects.
- Create labs from YAML files or pasted configurations.
- Define devices, networks, links, startup configurations, and layouts.
- Apply YAML changes to existing stopped labs.
- Start with included OSPF, eBGP, and mixed-device examples.

YAML-created labs remain fully compatible with the visual editor, snapshots, and exports.

Migrating from another platform? TeraLab can adopt supported UNetLab, EVE-NG, and PNetLab image layouts without copying your entire image library.

### Live packet analysis

Troubleshoot network traffic without leaving your lab.

- Capture traffic from connected interfaces on running devices.
- Inspect live packet dissections, headers, details, and hex data.
- Monitor capture statistics and timestamps.
- Export captures as pcapng files.
- Stream captures directly to Wireshark.

The optional **TeraLab Capture Helper** lets you open authenticated captures in your locally installed Wireshark. It supports Windows, macOS, and Linux and does not require administrator privileges.

### Flexible networking

Connect devices and build networks ranging from isolated lab segments to controlled integrations with external infrastructure.

- Linux bridge and Open vSwitch networking.
- LACP support for EtherChannel labs.
- Imported network objects, including NAT and cloud networks.
- Optional connections to administrator-managed host bridges.

Host uplinks are explicitly configured by the server administrator. TeraLab does not automatically change host networking, firewall rules, or physical interfaces.

### Shared servers and user management

TeraLab supports both personal installations and multi-user lab servers.

Administrators can manage users, roles, lab permissions, account expiry, backups, and resource limits. API tokens and a documented API are also available for automation and integrations
