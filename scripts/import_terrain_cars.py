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
# model.vert turns this tag about the hinge in a car's lamps.json as its headlights open: the covers over the lamps.
POD_COVER = 7

# Some lamps are printed on the body atlas or share one lens with another signal. The apertures on each end are mirrored
# across the centerline. Each tuple is (center X, center Y, half-width, half-height) in model meters.
# Slots are tail lamps, reversing lamps, outer headlamps and inner headlamps. A zero width disables a slot.
LENSES = {
    "jaguar-xj220": [(0, 0, 0, 0), (.612, .665, .060, .033), (0, 0, 0, 0), (0, 0, 0, 0)],
    "mustang-gt": [(.567, .936, .168, .092), (.453, .874, .052, .032),
                   (.687, .698, .079, .076), (.352, .698, .077, .076)],
    "mclaren-f1": [(.495, .696, .068, .066), (.656, .696, .051, .052),
                   (.565, .558, .058, .058), (.695, .558, .058, .058)],
}
# Where a bulb sits behind a separate headlamp lens, as |x|, height and how far its glow reaches across and up, and
# a separate tail lamp lens as |x|, height and half sizes, all in meters. A lit lamp is brightest there. A car has up
# to two headlamp bulbs a side. The XJ220's are worked out from the lamps the importer builds for it.
HEAD_LENSES = {"srt-viper": [(.669, .539, .10, .10)]}
TAIL_LENSES = {"srt-viper": (.70, .665, .27, .06)}

# The XJ220's headlamps sit under two body-colored covers in its nose, which drop to show them. The download models
# each cover as a part of its own and leaves the space beneath it empty. The importer hinges each cover across its
# front tip, and builds the recess it drops into and two round lamps under the bodywork behind the opening.
JAGUAR_COVERS = ("object_20.003_paint_0", "object_20.033_paint_0")
JAGUAR_COVER_DROP = math.radians(28)
# A flat panel of the chassis under the bonnet has a front corner in the space behind each cover, across the inner
# lamp: the part, the corner as |x|, height and z in model meters, and the |x| it is pulled in to, clear of the lamps.
JAGUAR_PANEL, JAGUAR_PANEL_CORNER, JAGUAR_PANEL_INSET = "object_8_chassis_0", (.708, .631, 2.011), .60
# Centers of one side's two lamps as |x| and height, the radius of a lens and of its housing, how far the lamps'
# faces sit behind the rear edge of the opening and how far the housings reach back from there, all in meters.
JAGUAR_LAMPS = ((.702, .600), (.818, .600))
JAGUAR_LENS, JAGUAR_HOUSING, JAGUAR_LAMP_SETBACK, JAGUAR_LAMP_DEPTH = .044, .052, .057, .060
# Surfaces of the parts the importer builds: sRGB color, roughness, metalness and tag.
RECESS = ((10, 10, 11), .9, 0, BODY)
LAMP_HOUSING = ((22, 22, 24), .4, 0, BODY)
LAMP_RING = ((200, 204, 210), .18, 1, BODY)
LAMP_LENS = ((225, 230, 235), .1, .6, HEADLIGHT)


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


def outline(points, indices):
    # The edge of an open surface: the triangle edges that only one triangle uses, joined into a loop.
    def weld(p):
        return tuple(round(v, 4) for v in p)

    uses = defaultdict(int)
    for t in range(0, len(indices), 3):
        a, b, c = (weld(points[i]) for i in indices[t:t+3])
        for edge in ((a, b), (b, c), (c, a)):
            uses[tuple(sorted(edge))] += 1
    link = defaultdict(list)
    for (a, b), count in uses.items():
        if count == 1:
            link[a].append(b)
            link[b].append(a)
    if not link or any(len(ends) != 2 for ends in link.values()):
        raise ValueError("Expected a surface with one closed edge")
    # Start from the point farthest forward.
    loop = [max(link, key=lambda p: p[2])]
    while True:
        ahead = [p for p in link[loop[-1]] if len(loop) < 2 or p != loop[-2]][0]
        if ahead == loop[0]:
            break
        loop.append(ahead)
    if len(loop) != len(link):
        raise ValueError("Expected a surface with one closed edge")
    return loop


def jaguar_headlamps(points, indices):
    """Build the recess under the XJ220's right headlamp cover and the two lamps in it.

    points and indices are the cover's corners in model meters and its triangles. Returns the hinge the cover turns
    about as (height, z), the center of each lamp's face as (x, y, z), and the new triangles as (corners, normals,
    surface). The left side mirrors the right.
    """
    rim = outline(points, indices)
    hinge = (round(rim[0][1], 4), round(rim[0][2], 4))
    c, s = math.cos(-JAGUAR_COVER_DROP), math.sin(-JAGUAR_COVER_DROP)

    def lowered(p):
        # Where model.vert puts a point of the cover once the headlights are open.
        y, z = p[1]-hinge[0], p[2]-hinge[1]
        return (p[0], hinge[0] + c*y - s*z, hinge[1] + s*y + c*z)

    def minus(a, b):
        return [a[k]-b[k] for k in range(3)]

    def unit(v):
        length = math.hypot(*v)
        return [x/length for x in v]

    triangles = []

    def flat(corners, toward, surface):
        # A flat polygon as a fan, facing the point it is seen from.
        for b, d in zip(corners[1:], corners[2:]):
            tri = [corners[0], b, d]
            normal = cross(minus(b, tri[0]), minus(d, tri[0]))
            if math.hypot(*normal) < 1e-12:
                continue
            normal = unit(normal)
            if sum(n*v for n, v in zip(normal, minus(toward, tri[0]))) < 0:
                tri = [tri[0], d, b]
                normal = [-n for n in normal]
            triangles.append((tri, [normal]*3, surface))

    def smooth(corners, normals, surface):
        # A triangle of a curved surface, wound to face the way its normals point.
        facing = cross(minus(corners[1], corners[0]), minus(corners[2], corners[0]))
        if sum(f*sum(n[k] for n in normals) for k, f in enumerate(facing)) < 0:
            corners, normals = [corners[0], corners[2], corners[1]], [normals[0], normals[2], normals[1]]
        triangles.append((corners, normals, surface))

    # The floor lies just under the lowered cover. The opening's rear arc stays open: the lamps sit behind it, under
    # the bodywork, where the cover's rear edge swings past in front of them.
    rear_z = min(p[2] for p in rim)
    rear = [i for i, p in enumerate(rim) if p[2] < rear_z+.075]
    if rim[rear[0]][0] > rim[rear[-1]][0]:
        # Follow the edge from the tip along the inner side, so the rear arc runs from its inner end to its outer.
        rim = rim[:1] + rim[:0:-1]
        rear = [i for i, p in enumerate(rim) if p[2] < rear_z+.075]
    if rear != list(range(rear[0], rear[-1]+1)) or any(rim[i][0] >= rim[i+1][0] for i in rear[:-1]):
        raise ValueError("Expected the rear of the cover's edge in one run from its inner end to its outer end")
    floor = [(x, y-.03, z) for x, y, z in map(lowered, rim)]
    face_z = rear_z - JAGUAR_LAMP_SETBACK
    back_z = face_z - JAGUAR_LAMP_DEPTH
    bottom = min(p[1] for p in floor) - .005
    ceiling = {i: (rim[i][0], rim[i][1]-.02, back_z) for i in rear}
    back = {i: (rim[i][0], bottom, back_z) for i in rear}
    well = [sum(p[k] for p in rim+floor)/len(rim+floor) for k in range(3)]
    brow = [(rim[rear[0]][0]+rim[rear[-1]][0])/2, JAGUAR_LAMPS[0][1], (rear_z+back_z)/2]

    count = len(rim)
    for i in range(count):
        j = (i+1) % count
        if i in ceiling and j in ceiling:
            flat([rim[i], rim[j], ceiling[j], ceiling[i]], brow, RECESS)
            flat([ceiling[i], ceiling[j], back[j], back[i]], brow, RECESS)
        else:
            flat([rim[i], rim[j], floor[j], floor[i]], well, RECESS)
    for i in (rear[0], rear[-1]):
        flat([rim[i], ceiling[i], back[i], floor[i]], brow, RECESS)
    ground = [floor[i % count] for i in range(rear[-1], rear[0]+count+1)] + [back[i] for i in rear]
    middle = tuple(sum(p[k] for p in ground)/len(ground) for k in range(3))
    for a, b in zip(ground, ground[1:]+ground[:1]):
        flat([middle, a, b], (middle[0], middle[1]+1, middle[2]), RECESS)

    # Each lamp is a housing reaching forward from the back wall, a bright ring on its face and a domed lens.
    steps = 20
    lamps = []
    def headroom(x):
        # Height of the ceiling over a point this far out from the centerline.
        for i in rear[:-1]:
            (x0, y0, _), (x1, y1, _) = ceiling[i], ceiling[i+1]
            if x0 <= x <= x1:
                return y0 + (y1-y0)*(x-x0)/(x1-x0)
        raise ValueError("The Jaguar's headlamps do not fit the space behind their cover")

    around = [(math.cos(2*math.pi*k/steps), math.sin(2*math.pi*k/steps)) for k in range(steps+1)]
    for x, y in JAGUAR_LAMPS:
        if any(y+JAGUAR_HOUSING*up < bottom+.002 or y+JAGUAR_HOUSING*up > headroom(x+JAGUAR_HOUSING*out)-.002
               for out, up in around):
            raise ValueError("The Jaguar's headlamps do not fit the space behind their cover")
        lamps.append((x, y, face_z))

        def at(radius, k, z):
            return (x + radius*around[k][0], y + radius*around[k][1], z)

        # The lens is a cap of a sphere, 14 mm proud at its middle.
        rise = .014
        sphere = (JAGUAR_LENS**2 + rise**2)/(2*rise)
        rings = [(0., face_z+rise)]
        for ring in range(1, 5):
            radius = JAGUAR_LENS*ring/4
            rings.append((radius, face_z+rise-sphere+math.sqrt(sphere**2-radius**2)))

        def lens(ring, k):
            radius, z = rings[ring]
            point = at(radius, k, z)
            return point, unit(minus(point, (x, y, face_z+rise-sphere)))

        for k in range(steps):
            out = [(around[n][0], around[n][1], 0.) for n in (k, k+1)]
            smooth([at(JAGUAR_HOUSING, k, back_z), at(JAGUAR_HOUSING, k+1, back_z), at(JAGUAR_HOUSING, k+1, face_z)],
                   [out[0], out[1], out[1]], LAMP_HOUSING)
            smooth([at(JAGUAR_HOUSING, k, back_z), at(JAGUAR_HOUSING, k+1, face_z), at(JAGUAR_HOUSING, k, face_z)],
                   [out[0], out[1], out[0]], LAMP_HOUSING)
            flat([at(JAGUAR_HOUSING, k, face_z), at(JAGUAR_HOUSING, k+1, face_z), at(JAGUAR_LENS, k+1, face_z),
                  at(JAGUAR_LENS, k, face_z)], (x, y, face_z+1), LAMP_RING)
            for ring in range(4):
                a, b, d, e = lens(ring, k), lens(ring, k+1), lens(ring+1, k+1), lens(ring+1, k)
                if ring:
                    smooth([a[0], b[0], d[0]], [a[1], b[1], d[1]], LAMP_LENS)
                smooth([a[0], d[0], e[0]], [a[1], d[1], e[1]], LAMP_LENS)
    return hinge, lamps, triangles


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
    if slug == "jaguar-xj220":
        moved = 0
        for path, _, points, *_ in parts:
            if not path.endswith(JAGUAR_PANEL):
                continue
            for i, (x, y, z) in enumerate(points):
                at = (abs(x)*scale, (y-ground)*scale, (z-center)*scale)
                if max(abs(a-b) for a, b in zip(at, JAGUAR_PANEL_CORNER)) < .005:
                    points[i] = (math.copysign(JAGUAR_PANEL_INSET/scale, x), y, z)
                    moved += 1
        if moved != 2:
            raise ValueError("Expected the chassis panel's two front corners behind the Jaguar's headlamp covers")

    verts = bytearray()
    opaque, glass = [], []
    glass_alpha = 1
    wheel_counts = defaultdict(int)
    covers = JAGUAR_COVERS if slug == "jaguar-xj220" else ()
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
            if covers and path.endswith(covers):
                tag = POD_COVER
            elif transparent and (box[1][1]-ground)*scale > .95:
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

    pods = {"point": [0, 0, 0], "axis": [1, 0, 0], "angle": 0.0}
    head_lenses = HEAD_LENSES.get(slug)
    beams = None
    if covers:
        # Build the right side from its cover and mirror it for the left.
        _, _, points, _, _, corners = next(part for part in parts if part[0].endswith(covers)
                                           and sum(p[0] for p in part[2]) > 0)
        hinge, lamps, extra = jaguar_headlamps([(x*scale, (y-ground)*scale, (z-center)*scale) for x, y, z in points],
                                               corners)
        blank = atlas_uv(None, (0, 0))
        seen = {}
        for side in (1, -1):
            for tri, normals, (color, rough, metal, tag) in extra:
                for k in (0, 1, 2) if side > 0 else (0, 2, 1):
                    packed = VERTEX.pack(side*tri[k][0], tri[k][1], tri[k][2], round(32767*side*normals[k][0]),
                                         round(32767*normals[k][1]), round(32767*normals[k][2]), *blank, *color,
                                         round(255*rough), round(255*metal), tag)
                    if packed not in seen:
                        seen[packed] = len(verts)//VERTEX.size
                        verts.extend(packed)
                    opaque.append(seen[packed])
        # Only the covers turn. The lamps stay where they are and shine once the covers have dropped clear.
        pods = {"point": [0, *hinge], "axis": [1, 0, 0], "angle": round(-JAGUAR_COVER_DROP, 4), "covers": True}
        # The glow falls to about a tenth of its middle at the rim of a lens.
        reach = round(JAGUAR_LENS*.72, 4)
        head_lenses = [(round(x, 4), round(y, 4), reach, reach) for x, y, _ in lamps]
        middle = [round(sum(lamp[k] for lamp in lamps)/len(lamps), 4) for k in range(3)]
        beams = [{"position": [sign*middle[0], middle[1], round(middle[2]+.014, 4)], "direction": [0, -.01, .99995]}
                 for sign in [-1, 1]]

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
    profile = {"pods": pods,
               "headlamps": beams or [{"position": [round(sign*layout[0]*.85, 4), round(layout[3]*1.65, 4),
                                                    round(nose-.1, 4)],
                                       "direction": [0, -.01, .99995]} for sign in [-1, 1]],
               "wheelLayout": [round(v, 5) for v in layout], "rearHubHeight": round((axles[1][1]-ground)*scale, 5),
               "glassIndices": len(glass), "glassOpacity": round(glass_alpha, 4)}
    profile["reverseHousing"] = REVERSE_HOUSINGS[slug]
    if slug in BRAKE_HOUSINGS:
        profile["brakeHousing"] = BRAKE_HOUSINGS[slug]
    if slug in LENSES:
        profile["lensApertures"] = LENSES[slug]
    if head_lenses:
        profile["headLenses"] = head_lenses
    if slug in TAIL_LENSES:
        profile["tailLens"] = TAIL_LENSES[slug]
    (target/"lamps.json").write_text(json.dumps(profile, indent=2)+"\n")
    print(f"{slug}: {count} vertices, {len(indices)//3} triangles, {len(data):,} bytes")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("archives", type=Path, nargs="+", help="Original model ZIP files")
    for archive in parser.parse_args().archives:
        bake(archive)
