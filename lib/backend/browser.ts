import { ConvexHttpClient as RealConvexHttpClient } from "convex/browser";
import { IS_HOSTINGER_BACKEND } from "./config";
import { callHostingerRpc } from "./rpc";

export class ConvexHttpClient {
  private realClient: RealConvexHttpClient | null = null;

  constructor(url: string) {
    if (!IS_HOSTINGER_BACKEND) {
      this.realClient = new RealConvexHttpClient(url);
    }
  }

  async query<T = any>(ref: any, args: Record<string, any> = {}): Promise<T> {
    if (IS_HOSTINGER_BACKEND) {
      return callHostingerRpc<T>(ref, args, "query");
    }
    return this.realClient!.query(ref, args);
  }

  async mutation<T = any>(ref: any, args: Record<string, any> = {}): Promise<T> {
    if (IS_HOSTINGER_BACKEND) {
      return callHostingerRpc<T>(ref, args, "mutation");
    }
    return this.realClient!.mutation(ref, args);
  }

  async action<T = any>(ref: any, args: Record<string, any> = {}): Promise<T> {
    if (IS_HOSTINGER_BACKEND) {
      return callHostingerRpc<T>(ref, args, "action");
    }
    return this.realClient!.action(ref, args);
  }
}
