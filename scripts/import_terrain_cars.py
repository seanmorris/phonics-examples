"""Bake the five Sketchfab car archives for the Terrain Sandbox. Requires ImageMagick."""
import argparse
from collections import defaultdict
import gzip
import json
import math
from pathlib import Path
import struct
import subprocess
import zipfile

from import_terrain_vehicle import ASSETS, VERTEX, accessor, node_matrix, pieces, srgb


# Archive name, model directory, body length in meters, materials containing the tires.
CARS = {
    "jaguar_xj220_improved.zip": ("jaguar-xj220", 4.93, {"tyre"}),
    "the_mclaren_f1__sports_g.o.a.t..zip": ("mclaren-f1", 4.29, {"Frount_Wheel", "Rear_Wheel"}),
    "srt_viper_gts_with_interior.zip": ("srt-viper", 4.46, {"tyres", "Tarmac_Tyre_Wall"}),
    "ford_mustang_gt_2005.zip": ("mustang-gt", 4.77, {"Material.003", "Material.004", "Material.005"}),
    "toyota_supra_a80_1993.zip": ("supra-a80", 4.52, {"rubber.002"}),
}
BODY, WHEEL, TAIL, REVERSE, HEADLIGHT, PRINTED_LENSES, CALIPER, WINDOW = range(224, 232)

# Some lamps are printed on the body atlas or share one lens with another signal. The apertures on each end are mirrored
# across the centerline. Each tuple is (center X, center Y, half-width, half-height) in model meters.
# Slots are tail lamps, reversing lamps, outer headlamps and inner headlamps. A zero width disables a slot.
LENSES = {
    "jaguar-xj220": [(0, 0, 0, 0), (.612, .665, .060, .033), (0, 0, 0, 0), (0, 0, 0, 0)],
    "mustang-gt": [(.567, .936, .168, .092), (.453, .874, .052, .032),
                   (.687, .698, .079, .076), (.352, .698, .077, .076)],
    "mclaren-f1": [(.495, .696, .068, .066), (.656, .696, .051, .052),
                   (.631, .558, .197, .062), (0, 0, 0, 0)],
}


# Center of the right reversing lamp and the radius of its reflection on the housing, in model meters.
# The left lamp mirrors the right. Printed lenses share their center with the mask above.
REVERSE_HOUSINGS = {
    "jaguar-xj220": (*LENSES["jaguar-xj220"][1][:2], -2.37, .105),
    "mustang-gt": (*LENSES["mustang-gt"][1][:2], -2.305, .105),
    "mclaren-f1": (*LENSES["mclaren-f1"][1][:2], -1.85, .102),
    "supra-a80": (.286, .806, -2.15, .100),
    "srt-viper": (.443, .355, -2.147, .110),
}


# Small brake lamps set back behind a cover or grille also light their immediate surround.
BRAKE_HOUSINGS = {
    "jaguar-xj220": (.710, .584, -2.35, .108),
    "mclaren-f1": (*LENSES["mclaren-f1"][0][:2], -1.87, .095),
    "supra-a80": (.436, .807, -2.11, .126),
}


def bounds(points):
    return [(min(axis), max(axis)) for axis in zip(*points)]


def cross(a, b):
    return [a[1]*b[2] - a[2]*b[1], a[2]*b[0] - a[0]*b[2], a[0]*b[1] - a[1]*b[0]]


def primitives(scene, data, mustang):
    def orient(p):
        return (-p[2], p[1], p[0]) if mustang else tuple(p)

    def visit(index, parent, path):
        node = scene["nodes"][index]
        local = node_matrix(node)
        m = [sum(parent[4*k+r]*local[4*c+k] for k in range(4)) for c in range(4) for r in range(4)]
        path = path + "/" + node.get("name", "").lower()
        a, b, c = m[:3], m[4:7], m[8:11]
        cof = [cross(b, c), cross(c, a), cross(a, b)]
        mirrored = sum(x*y for x, y in zip(a, cof[0])) < 0
        if "mesh" in node:
            for part in scene["meshes"][node["mesh"]]["primitives"]:
                if part.get("mode", 4) == 1:  # The Mustang also exports loose guide edges.
                    continue
                if part.get("mode", 4) != 4:
                    raise ValueError("Expected triangle mesh")
                attr = part["attributes"]
                points = [orient([m[12+r]+sum(p[k]*m[4*k+r] for k in range(3)) for r in range(3)])
                          for p in accessor(scene, data, attr["POSITION"])]
                normals = []
                for n in accessor(scene, data, attr["NORMAL"]):
                    v = orient([sum(n[k]*cof[k][r] for k in range(3)) for r in range(3)])
                    length = math.hypot(*v) * (-1 if mirrored else 1)
                    normals.append([round(32767*x/length) for x in v] if length else [0, 32767, 0])
                uv = accessor(scene, data, attr["TEXCOORD_0"]) if "TEXCOORD_0" in attr else [(0, 0)]*len(points)
                indices = [i for i, in accessor(scene, data, part["indices"])]
                if mirrored:
                    indices[1::3], indices[2::3] = indices[2::3], indices[1::3]
                yield path, part["material"], points, normals, uv, indices
        for child in node.get("children", []):
            yield from visit(child, m, path)

    for root in scene["scenes"][scene.get("scene", 0)]["nodes"]:
        yield from visit(root, node_matrix({}), "")


def image_pixels(archive, scene, texture, width, height):
    source = scene["textures"][texture]["source"]
    image = archive.read(scene["images"][source]["uri"])
    return subprocess.run(["convert", "-limit", "thread", "1", "-", "-resize", f"{width}x{height}!",
                           "-alpha", "on", "-depth", "8", "rgba:-"], input=image, stdout=subprocess.PIPE,
                          check=True).stdout


def bake_atlas(scene, archive, parts):
    # Fit repeated UVs inside their own padded tile. This also handles exports using negative V coordinates.
    usage = defaultdict(list)
    for _, mat, _, _, uv, _ in parts:
        tex = scene["materials"][mat]["pbrMetallicRoughness"].get("baseColorTexture")
        if tex:
            usage[tex["index"]].extend(uv)
    cols = math.ceil(math.sqrt(len(usage)))
    rows = math.ceil(len(usage)/cols)
    tile = 768//cols
    size = (tile*cols, tile*rows + 8)
    pixels = bytearray(b"\xff"*(4*math.prod(size)))
    transforms = {}
    for slot, (texture, uv) in enumerate(usage.items()):
        (u0, u1), (v0, v1) = bounds(uv)
        lo = (math.floor(u0+.0001), math.floor(v0+.0001))
        repeat = (max(1, math.ceil(u1-.0001)-lo[0]), max(1, math.ceil(v1-.0001)-lo[1]))
        w, h = [(tile-8)//n for n in repeat]
        source = image_pixels(archive, scene, texture, w, h)
        x, y = slot%cols*tile, slot//cols*tile
        for row in range(tile):
            start = (row-4)%h*w*4
            line = source[start:start+4*w]
            padded = line[-16:] + line*(2+tile//w)
            offset = 4*((y+row)*size[0]+x)
            pixels[offset:offset+tile*4] = padded[:tile*4]
        transforms[texture] = (x+4-lo[0]*w, y+4-lo[1]*h, w, h)

    def atlas_uv(texture, uv):
        if texture is None:
            x, y = 4, size[1]-4
        else:
            x0, y0, w, h = transforms[texture]
            x, y = x0+uv[0]*w, y0+uv[1]*h
        return tuple(max(0, min(65535, round(65535*v/n))) for v, n in zip((x, y), size))
    return size, pixels, atlas_uv


def straighten_jaguar_front_wheels(parts, materials):
    # The XJ220 is modeled with 20 degrees of steering baked into its vertices.
    # Its tire, rim, rotor and caliper live in separate meshes; the two brake meshes span both axles.
    hubs = {}
    for _, mat, points, *_ in parts:
        if materials[mat]["name"] == "tyre" and points[0][2] > 0:
            x, _, z = [sum(pair)/2 for pair in bounds(points)]
            hubs[x > 0] = (x, z)
    if len(hubs) != 2:
        raise ValueError("Expected a tire on each front corner of the Jaguar")

    angle = math.radians(20)
    c, s = math.cos(angle), math.sin(angle)
    for path, mat, points, normals, _, _ in parts:
        if materials[mat]["name"] not in {"tyre", "disk", "caliper"} and not path.endswith("_rim_0"):
            continue
        for i, (x, y, z) in enumerate(points):
            if z <= 0:
                continue
            hx, hz = hubs[x > 0]
            dx, dz = x-hx, z-hz
            points[i] = (hx + c*dx - s*dz, y, hz + s*dx + c*dz)
            nx, ny, nz = normals[i]
            normals[i] = (round(c*nx - s*nz), ny, round(s*nx + c*nz))


def bake(source):
    slug, length, tires = CARS[source.name]
    target = ASSETS / slug
    with zipfile.ZipFile(source) as archive:
        scene = json.loads(archive.read("scene.gltf"))
        parts = list(primitives(scene, archive.read("scene.bin"), slug == "mustang-gt"))
        size, pixels, atlas_uv = bake_atlas(scene, archive, parts)
        license_text = archive.read("license.txt")

    mats = scene["materials"]
    if slug == "jaguar-xj220":
        straighten_jaguar_front_wheels(parts, mats)
    full = bounds(p for _, _, points, *_ in parts for p in points)
    scale = length/(full[2][1]-full[2][0])
    # Fit a separate axle to each end. Use absolute X so a mirrored tire can also describe its partner.
    axles = []
    for front in [True, False]:
        points = [(abs(x), y, z) for _, mat, pts, *_ in parts if mats[mat]["name"] in tires
                  for x, y, z in pts if (z > 0) == front]
        axle = bounds(points)
        axles.append([sum(pair)/2 for pair in axle] + [(axle[0][1]-axle[0][0])/2, (axle[1][1]-axle[1][0])/2])
    ground = min(a[1]-a[4] for a in axles)
    center = (axles[0][2]+axles[1][2])/2

    verts = bytearray()
    opaque, glass = [], []
    glass_alpha = 1
    wheel_counts = defaultdict(int)
    # The McLaren supplies one metal/roughness map per material. Bake those factors into the packed vertices.
    surface_maps = {}
    with zipfile.ZipFile(source) as archive:
        for m in mats:
            tex = m["pbrMetallicRoughness"].get("metallicRoughnessTexture")
            if tex and tex["index"] not in surface_maps:
                surface_maps[tex["index"]] = image_pixels(archive, scene, tex["index"], 128, 128)
    for path, mat, points, normals, uv, indices in parts:
        m = mats[mat]
        name = m["name"]
        pbr = m["pbrMetallicRoughness"]
        factor = pbr.get("baseColorFactor", [1]*4)
        rgb = [srgb(c) for c in factor[:3]]
        tex = pbr.get("baseColorTexture", {}).get("index")
        mr_map = surface_maps.get(pbr.get("metallicRoughnessTexture", {}).get("index"))
        transparent = name.lower() == "glass"
        if transparent:
            glass_alpha = factor[3]
        corner_tags = [BODY]*len(indices)
        for group in pieces([tuple(round(v*scale, 5) for v in p) for p in points], indices):
            corners = {indices[i] for t in group for i in range(3*t, 3*t+3)}
            box = bounds(points[i] for i in corners)
            z = sum(box[2])/2
            a = axles[0 if z > 0 else 1]
            wheel = all(abs(abs(points[i][0])-a[0]) <= a[3]+.035/scale and
                        math.hypot(points[i][1]-a[1], points[i][2]-a[2]) <= a[4]*1.10 for i in corners)
            tag = BODY
            # Cabin panes in the four glazed cars reach the roofline. Test the whole connected pane:
            # several exports also put the headlamp covers and mirror glass in this material.
            if transparent and (box[1][1]-ground)*scale > .95:
                tag = WINDOW
            elif name in tires or (wheel and "caliper" not in name.lower()):
                tag = WHEEL
                wheel_counts[(box[0][0] > 0, z > 0)] += len(group)
            elif slug == "jaguar-xj220" and name == "caliper":
                tag = CALIPER
            elif slug == "supra-a80" and name == "tail_lights" and z < 0:
                # The inner circle is clear, the middle two red, and the outer one amber.
                lens_x = abs(sum(box[0])/2)*scale
                tag = REVERSE if lens_x < .34 else TAIL if lens_x < .54 else BODY
            elif slug == "jaguar-xj220" and name == "light" and z < 0 and box[1][0] > .62:
                # The clear/amber upper strip shares one textured piece. Only its inner lens reverses.
                tag = PRINTED_LENSES
            elif "rev_glass" in path:
                tag = REVERSE
            elif name in ("light", "tail_lights", "lights11") or ("light" in path and slug == "srt-viper"):
                tag = HEADLIGHT if z > 0 else TAIL
            for t in group:
                surface = tag
                if slug in ("mustang-gt", "mclaren-f1") and tag == BODY:
                    tri = [points[i] for i in indices[3*t:3*t+3]]
                    front = sum(p[2]-center for p in tri) > 0
                    reach = max((p[2]-center)*scale*(1 if front else -1) for p in tri)
                    if reach > length*.31:
                        lamps = LENSES[slug][2:] if front else LENSES[slug][:2]
                        xs = [abs(p[0])*scale for p in tri]
                        ys = [(p[1]-ground)*scale for p in tri]
                        for x, y, w, h in lamps:
                            if w and min(xs) <= x+w and max(xs) >= x-w and min(ys) <= y+h and max(ys) >= y-h:
                                surface = PRINTED_LENSES
                                break
                corner_tags[t*3:t*3+3] = [surface]*3
        out = glass if transparent else opaque
        seen = {}
        for idx, tag in zip(indices, corner_tags):
            key = (idx, tag)
            if key not in seen:
                x, y, z = points[idx]
                rough, metal = pbr.get("roughnessFactor", 1), pbr.get("metallicFactor", 1)
                if mr_map:
                    offset = 4*(math.floor(uv[idx][0]*128)%128 + 128*(math.floor(uv[idx][1]*128)%128))
                    rough *= mr_map[offset+1]/255
                    metal *= mr_map[offset+2]/255
                seen[key] = len(verts)//VERTEX.size
                verts.extend(VERTEX.pack(x*scale, (y-ground)*scale, (z-center)*scale, *normals[idx],
                                         *atlas_uv(tex, uv[idx]), *rgb, round(255*rough), round(255*metal), tag))
            out.append(seen[key])

    if len(wheel_counts) != 4:
        raise ValueError(f"{slug}: expected four animated wheels, got {wheel_counts}")
    count = len(verts)//VERTEX.size
    indices = opaque + glass
    data = struct.pack("<4I", count, len(indices), *size) + verts + struct.pack(f"<{len(indices)}H", *indices) + pixels
    if len(data) > 4194304 or count > 65536:
        raise ValueError(f"{slug} exceeds the sandbox mesh budget")
    target.mkdir(exist_ok=True)
    (target/"mesh.bin.gz").write_bytes(gzip.compress(data, mtime=0))
    (target/"license.txt").write_bytes(license_text)
    nose = (full[2][1]-center)*scale
    layout = [axles[0][0]*scale, axles[1][0]*scale, (axles[0][2]-center)*scale, (axles[0][1]-ground)*scale]
    profile = {"pods": {"point": [0, 0, 0], "axis": [1, 0, 0], "angle": 0.0},
               "headlamps": [{"position": [round(sign*layout[0]*.85, 4), round(layout[3]*1.65, 4), round(nose-.1, 4)],
                              "direction": [0, -.01, .99995]} for sign in [-1, 1]],
               "wheelLayout": [round(v, 5) for v in layout], "rearHubHeight": round((axles[1][1]-ground)*scale, 5),
               "glassIndices": len(glass), "glassOpacity": round(glass_alpha, 4)}
    profile["reverseHousing"] = REVERSE_HOUSINGS[slug]
    if slug in BRAKE_HOUSINGS:
        profile["brakeHousing"] = BRAKE_HOUSINGS[slug]
    if slug in LENSES:
        profile["lensApertures"] = LENSES[slug]
    (target/"lamps.json").write_text(json.dumps(profile, indent=2)+"\n")
    print(f"{slug}: {count} vertices, {len(indices)//3} triangles, {len(data):,} bytes")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("archives", type=Path, nargs="+", help="Original model ZIP files")
    for archive in parser.parse_args().archives:
        bake(archive)
