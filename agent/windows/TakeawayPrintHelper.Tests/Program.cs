using TakeawayPrintHelper;
using System.Text.Json;

void Check(bool value,string reason) { if(!value) throw new Exception(reason); }
var fullRoll=new System.Drawing.RectangleF(0,0,315,980);
var slip=TicketLayout.Lines(new Job("s","S1","shift-slip","pending",JsonDocument.Parse("""{"lines":[{"text":"Tiền mặt","value":"50.000 đ","bold":true}]}""").RootElement,""));
Check(slip.Count==1 && slip[0].Text=="Tiền mặt" && slip[0].RightText=="50.000 đ" && slip[0].Bold,"shift slip renders the original report row on bill paper");
var reprintedSlip=TicketLayout.Lines(new Job("s-copy","S1","shift-slip","pending",JsonDocument.Parse("""{"reprint":true,"lines":[{"text":"Tiền mặt","value":"50.000 đ","bold":true}]}""").RootElement,""));
Check(reprintedSlip.SequenceEqual(slip),"shift reprint must have exactly the same lines and formatting as original");
var safeReceipt=ReceiptPrintBounds.Calculate(315,980,80,fullRoll);
Check(safeReceipt.Width<=72*100f/25.4f && safeReceipt.Right<315,"80mm receipt fits 72mm print head even when driver reports full roll");
var narrowClip=new System.Drawing.RectangleF(10,8,260,950);
var clippedReceipt=ReceiptPrintBounds.Calculate(315,980,80,fullRoll,narrowClip);
Check(clippedReceipt.Left>=narrowClip.Left && clippedReceipt.Right<=narrowClip.Right,"receipt respects actual Windows graphics clip and offsets");
Check(ReceiptPrintBounds.Calculate(228,980,58,new System.Drawing.RectangleF(0,0,228,980)).Width<=48*100f/25.4f,"58mm receipt fits 48mm print head");
var job = new Job("j1","B1","label","printing",JsonDocument.Parse("{}").RootElement,"");
var api=new FakeApi(job); var printer=new FakePrinter(); var journal=new MemoryJournal();
var worker=new Worker(api,printer,journal);
await worker.OnceAsync(new Dictionary<string,string>{{"label","LABEL"}});
Check(printer.Calls==1 && api.LastStatus=="printed" && journal.Current is null,"normal routing and ack");
Check(api.Kinds.SequenceEqual(new[]{"label"}),"only configured kind claimed");
journal.Current=new Completion("j1","claim","uncertain","Interrupted");
await worker.OnceAsync(new Dictionary<string,string>{{"label","LABEL"}});
Check(printer.Calls==1 && api.LastStatus=="uncertain" && journal.Current is null,"recovery never reprints");
api.Job=job; api.FailFinish=true;
await worker.OnceAsync(new Dictionary<string,string>{{"label","LABEL"}});
Check(printer.Calls==2 && journal.Current?.Status=="printed","persist successful spool before ack");
api.FailFinish=false;
await worker.OnceAsync(new Dictionary<string,string>{{"label","LABEL"}});
Check(printer.Calls==2 && journal.Current is null,"ack retry never repeats spool");
printer.Throws=true; api.Job=job;
await worker.OnceAsync(new Dictionary<string,string>{{"label","LABEL"}});
Check(api.LastStatus=="uncertain","print exception conservatively uncertain");
var lines=TicketLayout.Lines(new Job("j2","B2","label","pending",JsonDocument.Parse("""{"storeName":"Xe","bill":{"id":"B2"},"item":{"name":"Trà đào","note":"Ít đá"},"labelNumber":2,"labelTotal":3}""").RootElement,""));
Check(lines.Any(x=>x.Text.Contains("Ít đá")) && lines.Any(x=>x.RightText.Contains("2/3")),"Vietnamese note and unit count");
var receipt=TicketLayout.Lines(new Job("r","B3","receipt","pending",JsonDocument.Parse("""{"storeName":"Xe","bill":{"id":"B3","note":"Giao tại cổng","items":[],"total":10000}}""").RootElement,""));
Check(receipt.Any(x=>x.Text.Contains("Giao tại cổng")),"receipt preserves bill-level note");
var styledBill=TicketLayout.Lines(new Job("styled","CART001","receipt","pending",JsonDocument.Parse("""{"storeName":"Bầu ơi","address":"123 Đường mới","bill":{"id":"CART001","tableNumber":"Mang về","cashierName":"Thu ngân 1","items":[{"name":"Trà đào","quantity":2,"price":25000,"lineTotal":50000,"note":"Ít đá"}],"total":45000,"discountAmount":5000,"paymentMethod":"cash","cashReceived":50000,"changeAmount":5000}}""").RootElement,""));
Check(styledBill.Any(x=>x.Style==TicketStyle.Brand && x.Text=="BẦU ƠI"),"receipt uses current store brand");
Check(styledBill.Any(x=>x.Style==TicketStyle.TableHeader && x.Cells!.SequenceEqual(new[]{"Tên hàng","Đ.Giá","SL","Thành tiền"})),"cafe receipt table columns");
Check(styledBill.Any(x=>x.Style==TicketStyle.Item && x.Cells![2]=="2" && x.Cells[3]=="50.000"),"item table aligns amount and quantity");
Check(styledBill.Any(x=>x.Text=="Tổng tiền hàng:" && x.RightText=="50.000 đ"),"gross total is payable plus discount, not payable twice discounted");
Check(styledBill.Any(x=>x.Text=="Tổng cộng:" && x.RightText=="45.000 đ"),"net total preserved");
Check(!styledBill.Any(x=>x.Text.Contains("ongquanxincamon") || x.Text.Contains("0772")),"no cafe contact or wifi copied to another store");
var promoJob = new Job("promo","D1","receipt","pending",JsonDocument.Parse("""
    {"storeName":"Disco 1","bill":{"id":"D1","tableNumber":"T01","items":[
      {"name":"Coldbrew Chanh Vàng","quantity":1,"price":35000,"lineTotal":35000},
      {"name":"Hồng Trà Nguyên Vị","quantity":4,"price":25000,"lineTotal":100000},
      {"name":"Lục Trà Bí Đao","quantity":5,"price":0,"lineTotal":0,"note":"Ly tặng · Mua 1 tặng 1"}
    ],"total":135000,"paymentMethod":"cash","cashReceived":150000,"changeAmount":15000}}
    """).RootElement,"");
var promoReceipt = TicketLayout.Lines(promoJob);
Check(promoReceipt.Any(row=>row.Style==TicketStyle.Item && row.Cells!.SequenceEqual(new[]{"Lục Trà Bí Đao","0","5","0"})),"gift quantities and zero prices appear on the bill");
Check(promoReceipt.Any(row=>row.Style==TicketStyle.Note && row.Text.Contains("Ly tặng · Mua 1 tặng 1")),"receipt identifies promotional drinks");
Check(promoReceipt.Any(row=>row.Style==TicketStyle.Total && row.RightText=="135.000 đ"),"bill total excludes gift value");
Check(promoReceipt.Any(row=>row.Text=="Tiền trả lại:" && row.RightText=="15.000 đ"),"bill prints the correct cash change");
var promoApi = new FakeApi(promoJob);
var promoPrinter = new FakePrinter();
await new Worker(promoApi,promoPrinter,new MemoryJournal()).OnceAsync(new Dictionary<string,string>{{"receipt","BILL"},{"label","LABEL"}});
Check(promoPrinter.Calls==1 && promoPrinter.LastPrinter=="BILL" && promoApi.LastStatus=="printed","promotion receipt is routed to the bill printer once");
Check(lines.Any(x=>x.Style==TicketStyle.LabelTitle && x.Text=="Trà đào"),"label emphasizes product name");
foreach(var tableName in new[]{"T1","Bàn T1"}) {
    var tableDocument=JsonSerializer.SerializeToElement(new {storeName="Xe",bill=new {id="B2",tableNumber=tableName},item=new {name="Trà đào",note="Ít đá"},labelNumber=1,labelTotal=1});
    var tableLines=TicketLayout.Lines(new Job("table","B2","label","pending",tableDocument,""));
    Check(tableLines.Any(row=>row.Style==TicketStyle.LabelFooter && row.Text=="T1 · #B2"),"label displays table name without table prefix");
}
// Cup notes must retain their own space on the standard 50x30mm label.
var notedLabel=TicketLayout.Lines(new Job("note","B2","label","pending",JsonDocument.Parse("""{"storeName":"Xe","bill":{"id":"B2"},"item":{"name":"Trà sữa trân châu","note":"Ít đá, 30% đường, không trân châu, để riêng topping và nắp ly, khách mang đi xa, không thêm sữa"},"labelNumber":1,"labelTotal":1}""").RootElement,""));
using(var labelProbe=new System.Drawing.Bitmap(600,360)) {
    labelProbe.SetResolution(100,100);
    using var labelGraphics=System.Drawing.Graphics.FromImage(labelProbe);
    var tableNote=notedLabel.Select(row=>row.Style==TicketStyle.LabelFooter?row with {Text="T1 · #B2",RightText="04/12/2026 15:00"}:row).ToList();
    TicketRenderer.DrawLabel(labelGraphics,new System.Drawing.RectangleF(6,6,184,106),tableNote);
}
var failingJournal=new BrokenJournal();var before=printer.Calls;api.Job=job;
try {await new Worker(api,printer,failingJournal).OnceAsync(new Dictionary<string,string>{{"label","LABEL"}});} catch(IOException) {}
Check(printer.Calls==before,"journal failure must never send anything to printer");
Console.WriteLine("Takeaway helper tests passed");
var encrypted=HelperSettingsStore.Protect("test-token-only");
Check(encrypted!="test-token-only" && HelperSettingsStore.Unprotect(encrypted)=="test-token-only","remembered token is protected for current Windows user");
Check(AppInstaller.StartupName!="TNCompany-InventoryPrintHelper" && AppInstaller.InstalledExecutable.Contains("TakeawayPrintHelper"),"setup and startup isolated from cafe and inventory helpers");
var installTest=Path.Combine(Path.GetTempPath(),"tn-takeaway-setup-"+Guid.NewGuid());Directory.CreateDirectory(installTest);
var installSource=Path.Combine(installTest,"source.exe");var installTarget=Path.Combine(installTest,"installed.exe");File.WriteAllText(installSource,"version1");
Check(AppInstaller.NeedsInstall(installSource,installTarget),"first run needs install");File.Copy(installSource,installTarget);
Check(!AppInstaller.NeedsInstall(installSource,installTarget),"same installer opens installed app without setup again");File.WriteAllText(installSource,"version2");
Check(AppInstaller.NeedsInstall(installSource,installTarget),"updated installer can upgrade app");
var settingsPath=Path.Combine(installTest,"settings.json");
HelperSettingsStore.Save(settingsPath,new HelperSettings("https://example.invalid/api","cashier","BP-T3","365B","80",50,30,"cart","Xe",encrypted,true));
var remembered=HelperSettingsStore.Load(settingsPath)!;
Check(remembered.AutoStart && remembered.StoreId=="cart" && remembered.Receipt=="BP-T3" && HelperSettingsStore.Unprotect(remembered.ProtectedToken)=="test-token-only","startup restores store, printers and protected session");
Check(!File.ReadAllText(settingsPath).Contains("test-token-only"),"settings never store plaintext token");
if(args.Length==2 && args[0]=="--preview") {
    Directory.CreateDirectory(args[1]);
    using var probe=new System.Drawing.Bitmap(2,2);probe.SetResolution(100,100);using var metrics=System.Drawing.Graphics.FromImage(probe);
    var width=80*100f/25.4f;var content=width-24;
    var heights=styledBill.Select(row=>TicketRenderer.RowHeight(metrics,row,content)).ToArray();
    using var image=new System.Drawing.Bitmap((int)Math.Ceiling(width*3),(int)Math.Ceiling((heights.Sum()+40)*3));image.SetResolution(100,100);
    using(var graphics=System.Drawing.Graphics.FromImage(image)) {graphics.Clear(System.Drawing.Color.White);graphics.ScaleTransform(3,3);float y=12;for(var i=0;i<styledBill.Count;i++){TicketRenderer.DrawRow(graphics,styledBill[i],new System.Drawing.RectangleF(12,y,content,heights[i]));y+=heights[i];}}
    image.SetResolution(300,300);image.Save(Path.Combine(args[1],"bill-80mm.png"));
    using var labelImage=new System.Drawing.Bitmap((int)Math.Ceiling(50*300f/25.4f),(int)Math.Ceiling(30*300f/25.4f));labelImage.SetResolution(100,100);
    var previewLabel=notedLabel.Select(row=>row.Style==TicketStyle.LabelFooter?row with {Text="T1 · #B2",RightText="04/12/2026 15:00"}:row).ToList();
    using(var graphics=System.Drawing.Graphics.FromImage(labelImage)){graphics.Clear(System.Drawing.Color.White);graphics.ScaleTransform(3,3);TicketRenderer.DrawLabel(graphics,new System.Drawing.RectangleF(6,6,184,106),previewLabel);}
    labelImage.SetResolution(300,300);labelImage.Save(Path.Combine(args[1],"tem-50x30mm.png"));
    Console.WriteLine("Rendered bill and label preview");
}

sealed class FakeApi(Job job):IJobApi {
 public Job? Job=job; public string LastStatus=""; public bool FailFinish; public string[] Kinds=[];
 public Task<Claim?> ClaimAsync(string[] kinds) {Kinds=kinds;var j=Job;Job=null;return Task.FromResult(j is null?null:new Claim(j,"claim"));}
 public Task FinishAsync(Completion c) {if(FailFinish)throw new Exception("offline");LastStatus=c.Status;return Task.CompletedTask;}
}
sealed class FakePrinter:IJobPrinter {public int Calls; public bool Throws; public string LastPrinter=""; public void Print(Job job,string name) {Calls++;LastPrinter=name;if(Throws)throw new Exception("spool uncertain");}}
sealed class MemoryJournal:IJournal {public Completion? Current; public Completion? Read()=>Current; public void Write(Completion c)=>Current=c;public void Clear()=>Current=null;}
sealed class BrokenJournal:IJournal {public Completion? Read()=>null;public void Write(Completion c)=>throw new IOException("disk full");public void Clear(){}}
